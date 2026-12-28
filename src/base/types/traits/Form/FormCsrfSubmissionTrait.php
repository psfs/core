<?php

namespace PSFS\base\types\traits\Form;

/**
 * Checks the CSRF token pair submitted with a form against the session storage.
 */
trait FormCsrfSubmissionTrait
{
    protected $fields = [];

    protected $crfs;

    abstract protected function isPostMethod(): bool;

    abstract protected function resolveCsrfFieldNames(): array;

    abstract protected function getCsrfFormKey(): string;

    abstract protected function isValidCsrfTokenValue(string $token): bool;

    abstract protected function isValidCsrfTokenKey(string $tokenKey): bool;

    abstract protected function purgeExpiredCsrfStorage(array $storage): array;

    abstract protected function getCsrfStorage(): array;

    abstract protected function setCsrfStorage(array $storage): void;

    abstract protected function isStoredTokenEntryValid(mixed $entry, string $formKey): bool;

    /**
     * @param string $tokenField
     * @return bool
     */
    protected function existsFormToken($tokenField)
    {
        if (!$this->isPostMethod()) {
            return true;
        }
        [, $tokenKeyField] = $this->resolveCsrfFieldNames();
        if (!$this->hasTokenFields($tokenField, $tokenKeyField)) {
            return false;
        }

        [$submittedToken, $submittedTokenKey] = $this->readSubmittedTokenPair($tokenField, $tokenKeyField);
        if ($submittedToken === null || $submittedTokenKey === null) {
            return false;
        }

        if (!$this->isSubmittedTokenPairValid($submittedToken, $submittedTokenKey)) {
            return false;
        }

        $formKey = $this->getCsrfFormKey();
        return $this->validateStoredTokenSubmission($submittedToken, $submittedTokenKey, $formKey);
    }

    protected function isSubmittedTokenPairValid(string $submittedToken, string $submittedTokenKey): bool
    {
        if (!$this->isValidCsrfTokenValue($submittedToken)) {
            $this->purgeSubmittedTokenIfNeeded($submittedTokenKey);
            return false;
        }

        return $this->isValidCsrfTokenKey($submittedTokenKey);
    }

    protected function validateStoredTokenSubmission(string $submittedToken, string $submittedTokenKey, string $formKey): bool
    {
        $storage = $this->purgeExpiredCsrfStorage($this->getCsrfStorage());
        $entry = $storage[$submittedTokenKey] ?? null;
        if (!is_array($entry)) {
            $this->setCsrfStorage($storage);
            return false;
        }

        if (!$this->isStoredTokenEntryValid($entry, $formKey)) {
            unset($storage[$submittedTokenKey]);
            $this->setCsrfStorage($storage);
            return false;
        }

        $sessionToken = (string)($entry['token'] ?? '');
        $valid = hash_equals($sessionToken, $submittedToken);
        unset($storage[$submittedTokenKey]);
        $this->setCsrfStorage($storage);
        $this->crfs = $sessionToken;

        return $valid;
    }

    protected function hasTokenFields($tokenField, string $tokenKeyField): bool
    {
        if ($tokenField === null) {
            return false;
        }

        return array_key_exists($tokenField, $this->fields)
            && array_key_exists($tokenKeyField, $this->fields);
    }

    /**
     * @return array{0:?string,1:?string}
     */
    protected function readSubmittedTokenPair(string $tokenField, string $tokenKeyField): array
    {
        if (!array_key_exists('value', $this->fields[$tokenField])) {
            return [null, null];
        }
        if (!array_key_exists('value', $this->fields[$tokenKeyField])) {
            return [null, null];
        }

        return [
            (string)$this->fields[$tokenField]['value'],
            (string)$this->fields[$tokenKeyField]['value'],
        ];
    }

    protected function purgeSubmittedTokenIfNeeded(string $submittedTokenKey): void
    {
        $storage = $this->getCsrfStorage();
        if (!$this->isValidCsrfTokenKey($submittedTokenKey) || !array_key_exists($submittedTokenKey, $storage)) {
            return;
        }

        unset($storage[$submittedTokenKey]);
        $this->setCsrfStorage($storage);
    }
}
