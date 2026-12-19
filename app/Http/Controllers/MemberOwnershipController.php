<?php

namespace App\Http\Controllers;

use App\Exceptions\SystemException;
use App\Models\User;
use App\Services\AppMaps;
use App\Support\Maps\MemberScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

/**
 * Hands a shared list over to another member (Pane#246). The creator column is read-only for the generic CRUD
 * route, so this is the one way ownership changes. It works for any table whose members rule carries `managed_by`.
 */
class MemberOwnershipController extends Controller
{
    /**
     * `PUT /api/v1/members/{subject}/{key}/owner` with `{"owner": "<member uuid>"}`: the signed-in owner makes
     * another member of the list the owner; the successor is promoted to edit when needed.
     */
    public function update(Request $request, string $subject, string $key): JsonResponse
    {
        $requestId = $request->header('X-Request-Id');
        $requestId = is_string($requestId) && Str::isUuid($requestId) ? $requestId : (string) Str::uuid();
        $user = $request->user();
        if (! $user instanceof User) {
            return $this->fail('authentication_required', 'Authentication is required.', Response::HTTP_UNAUTHORIZED, $requestId);
        }

        $body = $request->json()->all();
        $owner = $body['owner'] ?? null;
        if (array_diff(array_keys($body), ['owner']) !== [] || ! is_string($owner) || $owner === '') {
            return $this->fail('validation_failed', 'The owner field must be the uuid of another member.', Response::HTTP_UNPROCESSABLE_ENTITY, $requestId);
        }

        try {
            $scope = app(AppMaps::class)->memberScope(Str::snake($subject), $user);
            if (! $scope instanceof MemberScope || ! $scope->managesMembers()) {
                return $this->fail('not_found', 'This table has no ownership rule.', Response::HTTP_NOT_FOUND, $requestId);
            }
            $result = $scope->handOver($key, $owner);
        } catch (SystemException $e) {
            $code = match ($e->getCode()) {
                Response::HTTP_FORBIDDEN => 'forbidden',
                Response::HTTP_NOT_FOUND => 'not_found',
                Response::HTTP_UNPROCESSABLE_ENTITY => 'validation_failed',
                Response::HTTP_CONFLICT => 'conflict',
                default => 'server_error',
            };

            return $this->fail($code, $e->getMessage(), $e->getCode() ?: Response::HTTP_INTERNAL_SERVER_ERROR, $requestId);
        }

        return response()->json(['data' => $result, 'meta' => ['request_id' => $requestId]])->header('X-Request-Id', $requestId);
    }

    private function fail(string $code, string $message, int $status, string $requestId): JsonResponse
    {
        return response()->json([
            'error' => ['code' => $code, 'message' => $message, 'request_id' => $requestId],
        ], $status)->header('X-Request-Id', $requestId);
    }
}
