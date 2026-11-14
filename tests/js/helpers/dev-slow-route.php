<?php

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

return function (Request $request, string $sessionId): ?JsonResponse {
    if ($sessionId === 'dev-slow-test') {
        sleep(2);

        return response()->json([
            'status' => 'slow_done',
            'finished_at' => microtime(true),
        ]);
    }

    if ($sessionId === 'dev-fast-test') {
        return response()->json([
            'status' => 'fast_done',
            'finished_at' => microtime(true),
        ]);
    }

    return null;
};
