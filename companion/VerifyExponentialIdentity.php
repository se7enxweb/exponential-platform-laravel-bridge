<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Laravel\Companion;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Laravel middleware for proxy mode: applies the identity the Exponential platform signed for this
 * request. It has no dependency on the platform's code, so `exponential:kernel:add laravel` copies
 * it into the Laravel application (app/Http/Middleware) and registers it in bootstrap/app.php.
 *
 * Settings (environment): EXP_MKB_INSTANCE, EXP_MKB_KEYS_FILE (JSON key id => base64 secret) or
 * EXP_MKB_KEYS, EXP_MKB_USERS (platform-master, two-way, separate), EXP_MKB_LINK_BY_LOGIN.
 *
 * The user is set for this request only (no Laravel session login), from the column
 * `exp_mkb_user_id` of the users table, or by e-mail/name when EXP_MKB_LINK_BY_LOGIN is on.
 * Anything unsigned or badly signed is ignored and logged, never believed.
 */
final class VerifyExponentialIdentity
{
    public const string HEADER = 'X-Exp-Kernel-Identity';

    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->headers->get(self::HEADER);
        $request->headers->remove(self::HEADER);
        if (null !== $token && '' !== $token) {
            try {
                // Replays are refused across every worker of the pool through Laravel's cache.
                $remember = static fn (string $nonce, int $until): bool => \Illuminate\Support\Facades\Cache::add('exp_mkb_nonce_' . hash('sha256', $nonce), 1, max(1, $until - time()));
                $claims = AssertionCheck::verify($token, $request->getMethod(), $request->getPathInfo(), (string) $request->getContent(), AssertionCheck::keysFromEnvironment(), (string) getenv('EXP_MKB_INSTANCE'), null, $remember);
                $request->attributes->set('exp_mkb_claims', $claims);
                if ('separate' !== (getenv('EXP_MKB_USERS') ?: 'platform-master') && null !== ($claims['sub'] ?? null)) {
                    $user = self::linkedUser($claims);
                    if (null !== $user) {
                        Auth::setUser($user);
                    }
                }
            } catch (\RuntimeException $e) {
                logger()->warning('exp-mkb-companion: identity refused: ' . $e->getMessage());
            }
        }

        return $next($request);
    }

    /** @param array<string, mixed> $claims */
    private static function linkedUser(array $claims): ?\Illuminate\Contracts\Auth\Authenticatable
    {
        $model = config('auth.providers.users.model');
        if (!\is_string($model) || !class_exists($model)) {
            return null;
        }
        try {
            $user = $model::query()->where('exp_mkb_user_id', (string) $claims['sub'])->first();
        } catch (\Throwable) {
            $user = null;
        }
        if (null === $user && getenv('EXP_MKB_LINK_BY_LOGIN') && !empty($claims['login'])) {
            $user = $model::query()->where('email', (string) $claims['login'])->orWhere('name', (string) $claims['login'])->first();
        }

        return $user;
    }
}
