<?php
declare(strict_types=1);

namespace Kidonest\Product;

use finfo;
use InvalidArgumentException;
use RuntimeException;

final class ProductImageStorage
{
    private const MAX_IMAGES = 5;
    private const MAX_BYTES = 5242880;
    private const ALLOWED_MIME_TYPES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
    ];

    public static function store(mixed $files, string $productName): array
    {
        if ($files === null) {
            return [];
        }
        if (!is_array($files)
            || !is_array($files['name'] ?? null)
            || !is_array($files['tmp_name'] ?? null)
            || !is_array($files['error'] ?? null)
            || !is_array($files['size'] ?? null)
        ) {
            throw new InvalidArgumentException('Product images are invalid.');
        }

        $names = $files['name'];
        $temporaryPaths = $files['tmp_name'];
        $errors = $files['error'];
        $sizes = $files['size'];
        if (count($names) > self::MAX_IMAGES) {
            throw new InvalidArgumentException('Choose no more than five product images.');
        }

        $directory = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR
            . 'storage' . DIRECTORY_SEPARATOR . 'products';
        if (!is_dir($directory)
            && !mkdir($directory, 0700, true)
            && !is_dir($directory)
        ) {
            throw new RuntimeException('Product image storage is unavailable.');
        }

        $detector = new finfo(FILEINFO_MIME_TYPE);
        $stored = [];
        try {
            foreach ($names as $index => $originalName) {
                $error = $errors[$index] ?? UPLOAD_ERR_NO_FILE;
                if ($error === UPLOAD_ERR_NO_FILE) {
                    continue;
                }
                if ($error !== UPLOAD_ERR_OK
                    || !is_string($temporaryPaths[$index] ?? null)
                    || !is_int($sizes[$index] ?? null)
                    || $sizes[$index] < 1
                    || $sizes[$index] > self::MAX_BYTES
                ) {
                    throw new InvalidArgumentException('Each image must be no larger than 5 MB.');
                }

                $temporaryPath = $temporaryPaths[$index];
                if (!is_uploaded_file($temporaryPath)) {
                    throw new InvalidArgumentException('An uploaded product image is invalid.');
                }

                $mimeType = $detector->file($temporaryPath);
                if (!is_string($mimeType) || !isset(self::ALLOWED_MIME_TYPES[$mimeType])) {
                    throw new InvalidArgumentException('Use JPEG, PNG, WebP, or GIF product images.');
                }
                $imageInfo = getimagesize($temporaryPath);
                if (!is_array($imageInfo)
                    || ($imageInfo['mime'] ?? null) !== $mimeType
                    || ($imageInfo[0] ?? 0) > 12000
                    || ($imageInfo[1] ?? 0) > 12000
                ) {
                    throw new InvalidArgumentException('A product image is not a valid image file.');
                }

                $publicId = bin2hex(random_bytes(16));
                $storageName = bin2hex(random_bytes(24))
                    . '.' . self::ALLOWED_MIME_TYPES[$mimeType];
                $targetPath = $directory . DIRECTORY_SEPARATOR . $storageName;
                if (!move_uploaded_file($temporaryPath, $targetPath)) {
                    throw new RuntimeException('A product image could not be stored.');
                }

                $altText = is_string($originalName)
                    ? pathinfo($originalName, PATHINFO_FILENAME)
                    : $productName;
                $altText = trim(preg_replace('/[\x00-\x1F\x7F]/u', '', $altText) ?? '');
                $altText = function_exists('mb_substr')
                    ? mb_substr($altText, 0, 180, 'UTF-8')
                    : substr($altText, 0, 180);

                $stored[] = [
                    'publicId' => $publicId,
                    'storageName' => $storageName,
                    'mimeType' => $mimeType,
                    'altText' => $altText !== '' ? $altText : $productName,
                    'path' => $targetPath,
                ];
            }
        } catch (\Throwable $exception) {
            self::removePaths(array_column($stored, 'path'));
            throw $exception;
        }

        return $stored;
    }

    public static function path(string $storageName): string
    {
        if (preg_match('/^[a-f0-9]{48}\.(?:jpg|png|webp|gif)$/D', $storageName) !== 1) {
            throw new RuntimeException('Product image reference is invalid.');
        }

        return dirname(__DIR__, 2) . DIRECTORY_SEPARATOR
            . 'storage' . DIRECTORY_SEPARATOR . 'products'
            . DIRECTORY_SEPARATOR . $storageName;
    }

    public static function removeNames(array $storageNames): void
    {
        self::removePaths(array_map(
            static fn ($name): string => self::path((string) $name),
            $storageNames
        ));
    }

    public static function removePaths(array $paths): void
    {
        $failed = false;
        foreach ($paths as $path) {
            if (is_file($path) && !unlink($path)) {
                error_log('Product image cleanup failed.');
                $failed = true;
            }
        }
        if ($failed) {
            throw new RuntimeException('Product image cleanup could not be completed.');
        }
    }
}
