<?php

namespace App\Http\Controllers\Api;

use App\Application\Notification\NotificationService;
use App\Http\Controllers\Controller;
use App\Http\Resources\NotificationResource;
use App\Models\Identity\Funcionario;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    public function index(
        Request $request,
        NotificationService $notifications,
    ): JsonResponse {
        $validated = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        /** @var Funcionario $funcionario */
        $funcionario = $request->user();

        $workspaceId = (int) app('workspace_id');

        $page = $notifications->paginate(
            $funcionario,
            $workspaceId,
            (int) ($validated['per_page'] ?? 20),
        );

        return response()->json([
            'data' => NotificationResource::collection(
                $page->getCollection()
            )->resolve($request),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'unread_count' => $notifications->unreadCount(
                    $funcionario,
                    $workspaceId,
                ),
            ],
        ]);
    }

    public function unreadCount(
        Request $request,
        NotificationService $notifications,
    ): JsonResponse {
        /** @var Funcionario $funcionario */
        $funcionario = $request->user();

        return response()->json([
            'unread_count' => $notifications->unreadCount(
                $funcionario,
                (int) app('workspace_id'),
            ),
        ]);
    }

    public function markAsRead(
        Request $request,
        NotificationService $notifications,
        int $id,
    ): JsonResponse {
        /** @var Funcionario $funcionario */
        $funcionario = $request->user();

        $workspaceId = (int) app('workspace_id');

        $notification = $notifications->markAsRead(
            $funcionario,
            $workspaceId,
            $id,
        );

        return response()->json([
            'data' => (new NotificationResource($notification))
                ->resolve($request),
            'unread_count' => $notifications->unreadCount(
                $funcionario,
                $workspaceId,
            ),
        ]);
    }

    public function markAllAsRead(
        Request $request,
        NotificationService $notifications,
    ): JsonResponse {
        /** @var Funcionario $funcionario */
        $funcionario = $request->user();

        $workspaceId = (int) app('workspace_id');

        $updated = $notifications->markAllAsRead(
            $funcionario,
            $workspaceId,
        );

        return response()->json([
            'updated' => $updated,
            'unread_count' => $notifications->unreadCount(
                $funcionario,
                $workspaceId,
            ),
        ]);
    }
}
