<?php

namespace PSFS\base\types\traits\Security;

use PSFS\base\config\Config;
use PSFS\base\Logger;
use PSFS\base\types\helpers\AuthHelper;
use PSFS\base\types\helpers\CompatHelper;
use PSFS\base\types\helpers\Inspector;
use PSFS\base\types\helpers\ResponseHelper;

/**
 * Admin authentication of the Security singleton: finds the credentials of the request, checks them against the
 * admins file and binds the identity to the session. The class using it must provide `$authorized`, `$admin`,
 * the session helpers (SecureTrait) and `updateAdmin()` (ProfileTrait).
 */
trait AdminAuthenticationTrait
{
    /** Contract: declared by SecureTrait/Security. */
    private $authorized = false;

    /** Contract: declared by ProfileTrait. */
    protected $admin = null;

    abstract public function ensureSessionStarted(): static;

    abstract public function setSessionKey($key, $data = null);

    abstract protected function rememberInSession(string $key, mixed $data): void;

    abstract public function updateAdmin($alias, $profile);

    private function resolveAdminCredentials(array $admins, $user, $pass): array
    {
        $token = null;
        if (empty($user)) {
            Inspector::stats('[Auth] Checking Basic Auth');
            [$user, $token] = AuthHelper::checkBasicAuth($user, $pass, $admins);
        }
        if (empty($user)) {
            Inspector::stats('[Auth] Checking Basic Auth PSFS');
            [$user, $token] = AuthHelper::checkComplexAuth($admins);
        }
        if (empty($user)) {
            Inspector::stats('[Auth] Checking auth cookie token');
            [$user, $token] = AuthHelper::checkCookieToken($admins);
        }
        if (empty($user) && Config::getParam('enable.jwt', false)) {
            Inspector::stats('[Auth] Checking JWT Auth');
            [$user, $token] = AuthHelper::checkJwtAuth($admins);
        }
        return [$user, $token];
    }

    /**
     * Credentials sent in the request headers (Basic, the PSFS token, JWT) authenticate that request and nothing more:
     * no session is created for them, no id is rotated and no cookie is issued, so a client that sends them with every
     * call does not leave a session in the store for each one. A session that already exists (the request carries its
     * cookie) gets a new id when the identity is established, because the privileges change (session fixation).
     * Credentials that were typed in ($pass is known) are a login: the session is created, rotated and the cookie issued.
     */
    private function authorizeAdminCredentials(array $admins, $user, $token, $pass): void
    {
        if (empty($user) || empty($admins[$user])) {
            $this->revokeAdminIdentity();
            return;
        }
        $hash = $admins[$user]['hash'];
        $this->authorized = is_string($hash) && is_string($token) && hash_equals($hash, $token);
        if (!$this->authorized) {
            return;
        }
        $login = is_string($pass) && '' !== $pass;
        if ($login) {
            $this->ensureSessionStarted();
        }
        if (!$this->establishSessionIdentity($login)) {
            $this->authorized = false;
            $this->revokeAdminIdentity();
            Logger::log('Admin authentication rejected because the session ID could not be rotated', LOG_WARNING, null, false, 'security');
            return;
        }
        $this->updateAdmin($user, $admins[$user]['profile']);
        if ($login) {
            $this->issueAdminCookie($user, (string)$pass);
        }
        $this->rememberInSession(AuthHelper::ADMIN_ID_TOKEN, $this->admin);
    }

    private function revokeAdminIdentity(): void
    {
        $this->admin = null;
        $this->setSessionKey(AuthHelper::ADMIN_ID_TOKEN, null);
    }

    /**
     * @return bool false when the identity can not be bound to its session safely
     */
    private function establishSessionIdentity(bool $login): bool
    {
        if (PHP_SESSION_ACTIVE !== session_status()) {
            // a login needs its session; a call authenticated by headers does not
            return !$login;
        }

        return null !== $this->admin || false !== @session_regenerate_id(true);
    }

    private function issueAdminCookie(string $user, string $pass): void
    {
        $encrypted = CompatHelper::legacyEnabled(
            'auth.cookie.store_password',
            false,
            'auth.cookie.store_password=true stores the administrator credentials in the auth cookie; this setting will be removed'
        ) ? AuthHelper::encryptCookieCredentials("$user:$pass") : AuthHelper::encryptCookieToken($user, $pass);
        if (false === $encrypted) {
            Logger::log('Admin auth cookie was not issued because auth.cookie.secret is missing or invalid', LOG_ERR, null, false, 'security');
            return;
        }
        ResponseHelper::setCookieHeaders([
            [
                'name' => AuthHelper::generateProfileHash(),
                'value' => $encrypted,
                'http' => true,
                'domain' => '',
            ]
        ]);
    }
}
