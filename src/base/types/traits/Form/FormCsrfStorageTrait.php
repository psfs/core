<?php

namespace PSFS\base\types\traits\Form;

use PSFS\base\config\Config;
use PSFS\base\Request;
use PSFS\base\Security;

/**
 * Session storage, generation and format checks of the CSRF tokens of a form.
 */
trait FormCsrfStorageTrait
{
    abstract public function getName();

    /**
     * @return string
     */
    protected function getCsrfFormKey(): string
    {
        return $this->getName();
    }

    /**
     * @return int
     */
    protected function getCsrfExpiration(): int
    {
        $expiration = (int)Config::getParam('csrf.expiration', $this->csrfDefaultExpirationSeconds());
        return max(60, $expiration);
    }

    /**
     * @return string
     */
    protected function generateRandomToken(): string
    {
        try {
            return bin2hex(random_bytes(32));
        } catch (\Throwable) {
            return hash('sha256', uniqid('csrf', true) . microtime(true));
        }
    }

    /**
     * @return string
     */
    protected function generateTokenKey(): string
    {
        return hash('sha256', microtime(true) . ':' . $this->generateRandomToken() . ':' . mt_rand());
    }

    /**
     * @return array
     */
    protected function getCsrfStorage(): array
    {
        $storage = Security::getInstance()->getSessionKey($this->csrfSessionTokenKey());
        return is_array($storage) ? $storage : [];
    }

    /**
     * @param array $storage
     * @return void
     */
    protected function setCsrfStorage(array $storage): void
    {
        $security = Security::getInstance();
        $security->setSessionKey($this->csrfSessionTokenKey(), $storage);
        // Persist CSRF token state immediately to avoid losing it in flows that don't reach normal shutdown hooks.
        $security->updateSession();
    }

    /**
     * @param array $storage
     * @return array
     */
    protected function purgeExpiredCsrfStorage(array $storage): array
    {
        if (empty($storage)) {
            return [];
        }
        $now = time();
        foreach ($storage as $key => $entry) {
            $expiresAt = (int)($entry['expires_at'] ?? 0);
            if ($expiresAt < $now) {
                unset($storage[$key]);
            }
        }
        return $storage;
    }

    /**
     * @param string $tokenField
     * @return string
     */
    protected function extractSubmittedToken(string $tokenField): string
    {
        $requestData = Request::getInstance()->getData();
        $formName = $this->getName();
        if (!array_key_exists($formName, $requestData) || !is_array($requestData[$formName])) {
            return '';
        }
        return (string)($requestData[$formName][$tokenField] ?? '');
    }

    protected function isValidCsrfTokenValue(string $token): bool
    {
        return preg_match($this->csrfTokenRegex(), $token) === 1;
    }

    protected function isValidCsrfTokenKey(string $tokenKey): bool
    {
        return preg_match($this->csrfTokenRegex(), $tokenKey) === 1;
    }

    protected function csrfSessionTokenKey(): string
    {
        return '__PSFS_CSRF_FORM_TOKENS__';
    }

    protected function csrfDefaultExpirationSeconds(): int
    {
        return 1800;
    }

    protected function csrfTokenKeyFieldSuffix(): string
    {
        return '_token_key';
    }

    protected function csrfTokenRegex(): string
    {
        return '/^[a-f0-9]{64}$/';
    }
}
