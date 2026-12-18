<?php

namespace PSFS\base\types\traits\Admin;

use PSFS\base\admin\AdminApiResponse;
use PSFS\base\config\AdminForm;
use PSFS\base\exception\ApiException;
use PSFS\base\Security;
use PSFS\base\types\helpers\AdminPasswordPolicy;
use PSFS\base\types\helpers\CompatHelper;

/**
 * Validation and persistence steps shared by the create and update endpoints of the admin users API. The class
 * using it must provide `json()`, `adminForm()`, `requestPayload()` and `saveUser()`.
 */
trait AdminUserApiTrait
{
    abstract public function json($response, $status = 200);

    abstract protected function adminForm(): AdminForm;

    abstract protected function requestPayload(): array;

    abstract protected function saveUser(array $data): bool;

    /**
     * @return array<string,mixed>|null the submitted user values, null when the payload has no values object
     */
    private function userValues(): ?array
    {
        $values = $this->requestPayload()['values'] ?? null;
        return $this->isRecord($values) && $values !== [] ? $values : null;
    }

    private function invalidUserPayload(): string
    {
        return $this->json(AdminApiResponse::failure(t('Invalid user payload'), [
            'payload' => [t('Expected a values object')],
        ]), 422);
    }

    /**
     * @param array<string,mixed> $values
     */
    private function buildUserForm(array $values): AdminForm
    {
        $form = $this->adminForm();
        $form->setMethod('POST')->build();
        $form->setData($values);
        return $form;
    }

    /**
     * @param array<string,mixed> $values
     * @return array<string,string[]>|null the errors of the required fields and of the form, null when it is valid
     */
    private function userFormErrors(AdminForm $form, array $values): ?array
    {
        $errors = $this->requiredFieldErrors($values);
        if ($errors !== [] || !$form->isValid()) {
            return $errors + $this->fieldErrors($form);
        }
        return null;
    }

    /**
     * @param string[] $passwordErrors
     * @return array<string,string[]>|null
     */
    private function passwordErrors(array $passwordErrors): ?array
    {
        return [] === $passwordErrors ? null : ['password' => $passwordErrors];
    }

    private function persistUser(AdminForm $form, string $successMessage): string
    {
        if (!$this->saveUser($form->getData())) {
            return $this->json(AdminApiResponse::failure(
                t('Error while saving administrators, please verify filesystem permissions')
            ), 500);
        }

        return $this->json(AdminApiResponse::success([], $successMessage));
    }

    /**
     * The password policy also applies when a password is changed through update. An empty value keeps the
     * current one. security.password_policy.on_update=false restores the previous behaviour (deprecated).
     * @return string[]
     */
    private function updatedPasswordErrors(mixed $password): array
    {
        if (!is_string($password) || '' === $password) {
            return [];
        }
        $legacy = CompatHelper::legacyEnabled(
            'security.password_policy.on_update',
            true,
            'security.password_policy.on_update=false lets the admin users API set passwords that '
            . 'break the password policy; this switch will be removed'
        );
        return $legacy ? [] : AdminPasswordPolicy::validateNewPassword($password);
    }

    private function assertSuperAdminAccess(): void
    {
        $security = Security::getInstance();
        if (!$security->isSuperAdmin() && !Security::isTest()) {
            throw new ApiException(t('Restricted area'), 403);
        }
    }

    /** @param mixed $value */
    private function isRecord($value): bool
    {
        return is_array($value) && ($value === [] || array_is_list($value) === false);
    }

    private function isValidUsername(string $username): bool
    {
        return strlen($username) <= 120 && preg_match('/^[A-Za-z0-9._@_\-]+$/', $username) === 1;
    }

    /** @return array<string,string[]> */
    private function fieldErrors(AdminForm $form): array
    {
        $errors = [];
        foreach ($form->getFields() as $field => $definition) {
            if (is_array($definition) && !empty($definition['error'])) {
                $errors[(string) $field] = [(string) $definition['error']];
            }
        }

        return $errors;
    }

    /** @return array<string,string[]> */
    private function requiredFieldErrors(array $values): array
    {
        $errors = [];
        foreach (['username', 'password', 'profile'] as $field) {
            $value = $values[$field] ?? null;
            if ($value === null || (is_string($value) && trim($value) === '') || (is_array($value) && $value === [])) {
                $errors[(string) $field] = [strip_tags(str_replace(
                    '%s',
                    '<strong>' . $field . '</strong>',
                    t('Field %s is required')
                ))];
            }
        }

        return $errors;
    }
}
