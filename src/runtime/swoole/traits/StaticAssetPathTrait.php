<?php

namespace PSFS\runtime\swoole\traits;

use PSFS\base\types\helpers\LogHelper;

/**
 * Which files of the public directory a request may be served: no hidden files, no executable sources, and
 * nothing outside the public root (or the symlinked mount).
 */
trait StaticAssetPathTrait
{
    private static function blockedExtensions(): array
    {
        return ['php', 'phtml', 'phar', 'inc', 'twig', 'env', 'ini', 'sql', 'log', 'bak', 'lock'];
    }

    private function resolveRelativePathFromRequest(): ?string
    {
        $uriPath = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        if ($uriPath === '' || $uriPath === '/') {
            return null;
        }

        $relativePath = ltrim(rawurldecode($uriPath), '/');
        if ($relativePath === '' || str_contains($relativePath, "\0")) {
            return null;
        }

        return $relativePath;
    }

    private function resolveCandidateAssetPath(string $relativePath, ?string $symlinkMount = null): ?string
    {
        $publicRoot = realpath(WEB_DIR);
        if ($publicRoot === false || !$this->isServablePath($relativePath)) {
            return null;
        }

        $candidate = realpath($publicRoot . DIRECTORY_SEPARATOR . $relativePath);
        if ($candidate === false || !is_file($candidate)) {
            return null;
        }

        if (!$this->isWithinAllowedStaticRoot($candidate, $publicRoot, $relativePath, $symlinkMount)) {
            return null;
        }

        return $candidate;
    }

    /**
     * Never serves hidden files or directories (.env, .git, .htaccess) nor executable sources, even if they
     * sit in the public directory. swoole.static.allowed_extensions (CSV) restricts the served extensions
     * further, empty (default) allows any other extension.
     */
    private function isServablePath(string $relativePath): bool
    {
        if ($this->hasHiddenSegment($relativePath)) {
            return false;
        }
        $extension = strtolower(pathinfo($relativePath, PATHINFO_EXTENSION));
        if (in_array($extension, self::blockedExtensions(), true)) {
            return false;
        }
        $allowed = $this->allowedExtensions();
        return [] === $allowed || in_array($extension, $allowed, true);
    }

    private function hasHiddenSegment(string $relativePath): bool
    {
        foreach (explode('/', str_replace('\\', '/', $relativePath)) as $segment) {
            if (str_starts_with($segment, '.') && '.well-known' !== $segment) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return string[]
     */
    private function allowedExtensions(): array
    {
        $configured = strtolower((string)LogHelper::setting('swoole.static.allowed_extensions', ''));
        return array_values(array_filter(array_map('trim', explode(',', $configured))));
    }

    private function isWithinAllowedStaticRoot(
        string $candidate,
        string $publicRoot,
        string $relativePath,
        ?string $symlinkMount
    ): bool {
        if ($this->isWithinRoot($candidate, $publicRoot)) {
            return true;
        }
        $linkedRoot = $this->symlinkMountRoot($publicRoot, $relativePath, $symlinkMount);
        return null !== $linkedRoot && $this->isWithinRoot($candidate, $linkedRoot);
    }

    /**
     * Real directory a symlinked mount of the public directory points to, when the path goes through that mount.
     */
    private function symlinkMountRoot(string $publicRoot, string $relativePath, ?string $symlinkMount): ?string
    {
        $firstSegment = explode(DIRECTORY_SEPARATOR, $relativePath, 2)[0] ?? '';
        if ($firstSegment === '' || str_contains($firstSegment, '..') || trim((string)$symlinkMount, '/') !== $firstSegment) {
            return null;
        }
        $mountPath = $publicRoot . DIRECTORY_SEPARATOR . $firstSegment;
        $linkedRoot = is_link($mountPath) ? realpath($mountPath) : false;
        return false !== $linkedRoot && is_dir($linkedRoot) ? $linkedRoot : null;
    }

    private function isWithinRoot(string $candidate, string $root): bool
    {
        return $candidate === $root || str_starts_with($candidate, $root . DIRECTORY_SEPARATOR);
    }
}
