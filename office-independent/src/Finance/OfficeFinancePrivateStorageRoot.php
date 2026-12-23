<?php
declare(strict_types=1);

namespace Brebo\Office\Finance;

/**
 * Private Office-test draft storage.
 *
 * Manual Finance intake may use a dedicated 0700 child of the already
 * configured private document root. A background worker must use an
 * explicitly provisioned shared root; it never inherits the FPM-only fallback.
 */
final class OfficeFinancePrivateStorageRoot {
    private const FALLBACK_DIRECTORY = 'finance-drafts';

    public static function resolve(bool $create = false): ?string {
        if (getenv('OFFICE_BASE_PATH') !== '/office-test') {
            throw new \RuntimeException('Finance concept storage is test-only.');
        }

        $configured = getenv('OFFICE_FINANCE_UPLOAD_PRIVATE_ROOT');
        if (is_string($configured) && $configured !== '') {
            $root = self::validate($configured);
            $documents = (string)(getenv('OFFICE_DOCUMENT_STORAGE_ROOT') ?: '');
            if ($documents !== '') {
                $documentRoot = realpath($documents);
                if ($documentRoot !== false && $root === $documentRoot) {
                    throw new \RuntimeException('Finance storage must be a dedicated directory.');
                }
            }
            return $root;
        }

        // Queue processing runs under a separate service identity. It must
        // never fall back to the FPM-owned 0700 directory.
        if (self::queueEnabled()) {
            throw new \RuntimeException('Finance worker storage requires explicit provisioning.');
        }

        $base = self::validate((string)(getenv('OFFICE_DOCUMENT_STORAGE_ROOT') ?: ''));
        $target = $base . '/' . self::FALLBACK_DIRECTORY;
        if (is_link($target)) {
            throw new \RuntimeException('Unsafe Finance storage path.');
        }
        if (!file_exists($target)) {
            if (!$create) {
                return null;
            }
            $created = @mkdir($target, 0700);
            if (!$created && !is_dir($target)) {
                throw new \RuntimeException('Finance storage directory could not be created.');
            }
            if ($created && !@chmod($target, 0700)) {
                throw new \RuntimeException('Finance storage permissions could not be set.');
            }
        }
        if (is_link($target) || !is_dir($target)) {
            throw new \RuntimeException('Unsafe Finance storage directory.');
        }
        $root = realpath($target);
        if ($root === false || $root !== $target) {
            throw new \RuntimeException('Finance storage path is not canonical.');
        }
        self::assertOutsideWebAndRelease($root);
        $permissions = fileperms($root);
        if ($permissions === false || ($permissions & 07777) !== 0700 || !is_writable($root)) {
            throw new \RuntimeException('Finance storage must be private to the Office-test runtime.');
        }
        if (function_exists('posix_geteuid')) {
            $uid = posix_geteuid();
            if ($uid === 0 || fileowner($root) !== $uid) {
                throw new \RuntimeException('Finance storage runtime identity mismatch.');
            }
        }
        return $root;
    }

    private static function queueEnabled(): bool {
        return getenv('OFFICE_FINANCE_ENABLED') === 'enabled'
            && getenv('OFFICE_FINANCE_SCHEMA_VERIFIED') === 'enabled'
            && getenv('OFFICE_TEST_FINANCE_EXTRACTION_QUEUE_ENABLED') === 'enabled';
    }

    private static function validate(string $raw): string {
        if ($raw === '' || !str_starts_with($raw, '/') || is_link($raw)) {
            throw new \RuntimeException('Private Finance document storage is not configured.');
        }
        $root = realpath($raw);
        if ($root === false || $root === '/' || $root !== rtrim($raw, '/')
            || !is_dir($root) || !is_writable($root)) {
            throw new \RuntimeException('Private Finance document storage is unavailable.');
        }
        self::assertOutsideWebAndRelease($root);
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            throw new \RuntimeException('Finance storage must not run as root.');
        }
        return $root;
    }

    private static function assertOutsideWebAndRelease(string $path): void {
        $documentRootRaw = (string)($_SERVER['DOCUMENT_ROOT'] ?? '');
        $webRoot = $documentRootRaw !== '' ? realpath($documentRootRaw) : false;
        if ($webRoot !== false && ($path === $webRoot
            || str_starts_with($path, rtrim($webRoot, '/') . '/'))) {
            throw new \RuntimeException('Finance storage must be outside the web root.');
        }
        $releaseRoot = realpath(dirname(__DIR__, 2));
        if ($releaseRoot !== false && ($path === $releaseRoot
            || str_starts_with($path, rtrim($releaseRoot, '/') . '/'))) {
            throw new \RuntimeException('Finance storage must be outside the release.');
        }
    }
}
