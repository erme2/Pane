<?php

namespace App\Support;

use App\Exceptions\SystemException;
use Illuminate\Http\Response;

/**
 * The version of one CRUD row (Pane#285): a strong quoted ETag made from the row as the
 * caller reads it, so a read and a later `If-Match` agree without a version column.
 */
final class RowEtag
{
    /** @param array<string, mixed>|object $row the mapped row, as `GET /crud/{table}/{key}` returns it */
    public static function of(array|object $row): string
    {
        return '"row-'.substr(hash('sha256', json_encode($row, JSON_THROW_ON_ERROR)), 0, 32).'"';
    }

    /**
     * The row's version, when the caller sent `If-Match`; null when it did not (the write
     * then goes ahead, as it always has).
     *
     * @throws SystemException 400 for a header that is not one quoted strong ETag
     */
    public static function expected(?string $ifMatch): ?string
    {
        if ($ifMatch === null) {
            return null;
        }
        if (preg_match('/^"[^"]*"$/', trim($ifMatch)) !== 1) {
            throw new SystemException('The If-Match header must be a quoted strong ETag.', Response::HTTP_BAD_REQUEST);
        }

        return trim($ifMatch);
    }
}
