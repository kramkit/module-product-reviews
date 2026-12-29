<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model;

/** Convert native file and image warnings into failures without exposing file paths to shoppers. */
class FileOperation
{
    public static function attempt(callable $operation): mixed
    {
        set_error_handler(static function (): never {
            throw new \ErrorException('The file operation could not be completed.');
        }, E_WARNING);
        try {
            return $operation();
        } catch (\ErrorException) {
            return false;
        } finally {
            restore_error_handler();
        }
    }
}
