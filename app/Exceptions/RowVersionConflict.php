<?php

namespace App\Exceptions;

use Symfony\Component\HttpFoundation\Response;

/**
 * A CRUD update sent an If-Match that no longer matches the row. Answers 412 with data.code version_conflict (Pane#285).
 */
class RowVersionConflict extends SystemException
{
    public const ERROR_CODE = 'version_conflict';

    public function __construct()
    {
        parent::__construct('The resource version does not match the If-Match header.', Response::HTTP_PRECONDITION_FAILED);
    }
}
