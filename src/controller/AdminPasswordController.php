<?php

namespace PSFS\controller;

use PSFS\base\Request;
use PSFS\base\Security;
use PSFS\base\types\helpers\ResponseHelper;
use PSFS\base\types\helpers\AdminPasswordPolicy;
use PSFS\base\types\helpers\AuthHelper;
use PSFS\base\types\helpers\I18nHelper;
use PSFS\base\types\helpers\attributes\HttpMethod;
use PSFS\base\types\helpers\attributes\Route;
use PSFS\base\types\helpers\attributes\Visible;
use PSFS\controller\base\Admin;

/** Self-service password change screen for administrative users. */
final class AdminPasswordController extends Admin
{
    const CSRF_SESSION_KEY = '__PSFS_ADMIN_PASSWORD_CSRF__';

    #[HttpMethod('GET')]
    #[Route('/admin/password/change')]
    #[Visible(false)]
    public function form(): string
    {
        return $this->renderForm([]);
    }

    #[HttpMethod('POST')]
    #[Route('/admin/password/change')]
    #[Visible(false)]
    public function change(): string
    {
        $request = Request::getInstance()->getData();
        if (!$this->validCsrfToken($request['csrf'] ?? null)) {
            return $this->renderForm([t('The form session expired. A fresh form is ready; enter your details and submit again.')]);
        }

        $identity = Security::getInstance()->getAdmin();
        $username = is_array($identity) ? ($identity['alias'] ?? null) : null;
        $errors = AdminPasswordPolicy::changePassword(
            $username,
            $request['current_password'] ?? null,
            $request['new_password'] ?? null,
            $request['confirm_password'] ?? null
        );
        if ($errors) {
            return $this->renderForm($errors);
        }

        $security = Security::getInstance();
        if (method_exists($security, 'clearAdminAuthentication')) {
            $security->clearAdminAuthentication();
        } else {
            $security->setSessionKey(AuthHelper::ADMIN_ID_TOKEN, null);
        }
        ResponseHelper::setHeader('HTTP/1.1 303 See Other');
        ResponseHelper::setHeader('Location: /admin/login');
        return '';
    }

    private function renderForm(array $errors): string
    {
        $csrf = $this->issueCsrfToken();
        $locale = I18nHelper::extractLocale();
        $errorHtml = '';
        if ($errors) {
            $errorHtml = '<ul class="errors"><li>' . implode('</li><li>', array_map('htmlspecialchars', $errors)) . '</li></ul>';
        }
        $htmlLocale = str_replace('_', '-', $locale);
        return '<!doctype html><html lang="' . htmlspecialchars($htmlLocale, ENT_QUOTES, 'UTF-8') . '"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<title>' . htmlspecialchars(t('Change password'), ENT_QUOTES, 'UTF-8') . '</title><style>'
            . 'body{font:16px system-ui,sans-serif;background:#f4f6f8;margin:0;min-height:100vh;display:grid;place-items:center}'
            . 'main{background:white;padding:2rem;border-radius:12px;max-width:28rem;width:calc(100% - 4rem);box-shadow:0 8px 32px #1523341a}'
            . 'label{display:block;margin:1rem 0 .35rem}input{box-sizing:border-box;width:100%;padding:.7rem;border:1px solid #9aa7b5;border-radius:6px}'
            . 'button{margin-top:1.4rem;padding:.75rem 1rem;border:0;border-radius:6px;background:#174ea6;color:white;font-weight:600;cursor:pointer}'
            . 'p,li{line-height:1.5}.errors{color:#a12424;padding-left:1.25rem}'
            . '</style></head><body><main><h1>' . htmlspecialchars(t('Change password'), ENT_QUOTES, 'UTF-8') . '</h1>'
            . '<p>' . htmlspecialchars(t('To continue, confirm your current password and set a new password that meets the requirements.'), ENT_QUOTES, 'UTF-8') . '</p>'
            . $errorHtml
            . '<form method="post" action="/admin/password/change" autocomplete="on">'
            . '<input type="hidden" name="csrf" value="' . htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') . '">'
            . '<label for="current_password">' . htmlspecialchars(t('Current password'), ENT_QUOTES, 'UTF-8') . '</label><input id="current_password" name="current_password" type="password" autocomplete="current-password" required>'
            . '<label for="new_password">' . htmlspecialchars(t('New password'), ENT_QUOTES, 'UTF-8') . '</label><input id="new_password" name="new_password" type="password" autocomplete="new-password" required>'
            . '<label for="confirm_password">' . htmlspecialchars(t('Confirm new password'), ENT_QUOTES, 'UTF-8') . '</label><input id="confirm_password" name="confirm_password" type="password" autocomplete="new-password" required>'
            . '<p>' . htmlspecialchars(t('Use at least 10 characters, including an uppercase letter, a lowercase letter, a digit, and a special character.'), ENT_QUOTES, 'UTF-8') . '</p>'
            . '<button type="submit">' . htmlspecialchars(t('Save password'), ENT_QUOTES, 'UTF-8') . '</button></form></main></body></html>';
    }

    private function issueCsrfToken(): string
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            @session_start();
        }
        if (!isset($_SESSION) || !is_array($_SESSION)) {
            return '';
        }
        $_SESSION[self::CSRF_SESSION_KEY] = bin2hex(random_bytes(32));
        return $_SESSION[self::CSRF_SESSION_KEY];
    }

    private function validCsrfToken($token): bool
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            @session_start();
        }
        $expected = isset($_SESSION[self::CSRF_SESSION_KEY]) ? $_SESSION[self::CSRF_SESSION_KEY] : null;
        $valid = is_string($token) && is_string($expected) && $token !== '' && hash_equals($expected, $token);
        if ($valid) {
            unset($_SESSION[self::CSRF_SESSION_KEY]);
        }
        return $valid;
    }
}
