<?php

namespace App\Http\Controllers\API;

use App\Data\PermissionResult;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

class ApiController extends Controller
{
    protected function success(string $message = 'Success', mixed $data = null, int $code = 200): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => $data,
        ], $code);
    }

    /**
     * A refused display permission. The body carries `error_code` when there is one, so the app
     * can tell a paused display or one waiting for Pro apart from any other 400.
     */
    protected function permissionError(PermissionResult $permission): JsonResponse
    {
        $response = $this->error(message: $permission->message, code: $permission->code, errorCode: $permission->errorCode);

        if ($permission->displayName !== null) {
            $response->setData([...(array) $response->getData(true), 'display' => ['name' => $permission->displayName]]);
        }

        return $response;
    }

    protected function error(string $message = 'Error', mixed $errors = null, int $code = 400, ?string $errorCode = null): JsonResponse
    {
        // Log API errors for observability (skip 404s and auth errors to avoid noise)
        if ($code >= 500 || ($code >= 400 && $code < 404)) {
            logger()->warning('API error response', [
                'message' => $message,
                'code' => $code,
                'errors' => $errors,
                'route' => request()->route()?->getName(),
                'path' => request()->path(),
                'method' => request()->method(),
                'ip' => request()->ip(),
                'user_id' => auth()->id(),
            ]);
        }

        return response()->json([
            'success' => false,
            'message' => $message,
            'errors' => $errors,
            ...($errorCode ? ['error_code' => $errorCode] : []),
        ], $code);
    }
}
