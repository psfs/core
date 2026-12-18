<?php

namespace PSFS\controller;

use PSFS\base\Security;
use PSFS\base\admin\AdminApiResponse;
use PSFS\base\admin\AdminFrontendCsrf;
use PSFS\base\admin\AdminFormSchemaFactory;
use PSFS\base\config\AdminForm;
use PSFS\base\Request;
use PSFS\base\types\helpers\attributes\HttpMethod;
use PSFS\base\types\helpers\attributes\Route;
use PSFS\base\types\helpers\attributes\Visible;
use PSFS\base\types\helpers\AdminPasswordPolicy;
use PSFS\base\types\traits\Admin\AdminUserApiTrait;
use PSFS\controller\base\Admin;
use PSFS\services\AdminServices;

/** JSON-only user-management contract consumed by the native Admin 2.0 screen. */
class AdminFrontendUsersController extends Admin
{
    use AdminUserApiTrait;

    #[HttpMethod('GET')]
    #[Route('/admin/api/v2/users')]
    #[Visible(false)]
    public function index(): string
    {
        $this->assertSuperAdminAccess();
        $form = $this->adminForm();
        $form->build();

        return $this->json(AdminApiResponse::success([
            'users' => $this->sanitizeUsers($this->admins(), $this->profiles()),
            'form' => (new AdminFormSchemaFactory())->fromForm($form),
            'profiles' => $this->profiles(),
        ]));
    }

    #[HttpMethod('POST')]
    #[Route('/admin/api/v2/users')]
    #[Visible(false)]
    public function create(): string
    {
        AdminFrontendCsrf::assertValid();
        $this->assertSuperAdminAccess();
        $values = $this->userValues();
        if (null === $values) {
            return $this->invalidUserPayload();
        }

        $form = $this->buildUserForm($values);
        $errors = $this->userFormErrors($form, $values) ?? $this->passwordErrors(
            AdminPasswordPolicy::validateNewPassword($form->getFieldValue('password'))
        );
        if (null !== $errors) {
            return $this->json(AdminApiResponse::failure(t('Invalid user'), $errors), 422);
        }

        return $this->persistUser($form, t('User created successfully'));
    }

    #[HttpMethod('PUT')]
    #[Route('/admin/api/v2/users/{username}')]
    #[Visible(false)]
    public function update(string $username): string
    {
        AdminFrontendCsrf::assertValid();
        $this->assertSuperAdminAccess();
        if (!$this->isValidUsername($username) || !array_key_exists($username, $this->admins())) {
            return $this->json(AdminApiResponse::failure(
                t('User not found'),
                ['username' => [t('User not found')]]
            ), 404);
        }

        $values = $this->userValues();
        if (null === $values) {
            return $this->invalidUserPayload();
        }
        $submittedUsername = $values['username'] ?? $username;
        if (!is_string($submittedUsername) || $submittedUsername !== $username) {
            return $this->json(AdminApiResponse::failure(t('Invalid user payload'), [
                'username' => [t('Username cannot be changed')],
            ]), 422);
        }
        $values['username'] = $username;

        $form = $this->buildUserForm($values);
        $errors = $this->userFormErrors($form, $values) ?? $this->passwordErrors(
            $this->updatedPasswordErrors($form->getFieldValue('password'))
        );
        if (null !== $errors) {
            return $this->json(AdminApiResponse::failure(t('Invalid user'), $errors), 422);
        }

        return $this->persistUser($form, t('User updated successfully'));
    }

    #[HttpMethod('DELETE')]
    #[Route('/admin/api/v2/users')]
    #[Visible(false)]
    public function delete(): string
    {
        AdminFrontendCsrf::assertValid();
        $this->assertSuperAdminAccess();
        $payload = $this->requestPayload();
        $username = $payload['user'] ?? null;
        if (!is_string($username) || !$this->isValidUsername($username)) {
            return $this->json(AdminApiResponse::failure(
                t('Invalid request payload'),
                ['user' => [t('Invalid request payload')]]
            ), 422);
        }

        $this->deleteUser($username);
        return $this->json(AdminApiResponse::success([], t('User deleted successfully')));
    }

    protected function adminForm(): AdminForm
    {
        return new AdminForm();
    }

    /** @return array<string,mixed> */
    protected function requestPayload(): array
    {
        return Request::getInstance()->getRawData();
    }

    /** @return array<string,array<string,mixed>> */
    protected function admins(): array
    {
        return AdminServices::getInstance()->getAdmins();
    }

    /** @return array<string,string> */
    protected function profiles(): array
    {
        return Security::getProfiles();
    }

    /** @param array<string,mixed> $data */
    protected function saveUser(array $data): bool
    {
        return Security::save($data);
    }

    protected function deleteUser(string $username): void
    {
        Security::getInstance()->deleteUser($username);
    }

    /**
     * @param array<string,array<string,mixed>> $admins
     * @param array<string,string> $profiles
     * @return array<int,array{username:string,role:string,class:string,profile:string}>
     */
    private function sanitizeUsers(array $admins, array $profiles): array
    {
        $users = [];
        foreach ($admins as $username => $admin) {
            $users[] = [
                'username' => (string) $username,
                'role' => (string) ($profiles[(string) ($admin['profile'] ?? '')] ?? t('User')),
                'class' => (string) ($admin['class'] ?? ''),
                'profile' => (string) ($admin['profile'] ?? ''),
            ];
        }

        return $users;
    }
}
