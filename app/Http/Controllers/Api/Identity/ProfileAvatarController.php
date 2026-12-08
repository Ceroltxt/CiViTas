<?php

namespace App\Http\Controllers\Api\Identity;

use App\Http\Controllers\Controller;
use App\Services\Identity\ProfileAvatarService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProfileAvatarController extends Controller
{
    public function show(
        Request $request,
        ProfileAvatarService $avatars
    ): JsonResponse {
        return response()->json([
            'avatar' => $avatars->get(
                (int) $request->user()->getKey()
            ),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function store(
        Request $request,
        ProfileAvatarService $avatars
    ): JsonResponse {
        $request->validate([
            'avatar' => [
                'required',
                'file',
                'image',
                'mimes:jpg,jpeg,png,gif',
                'max:2048',
                'dimensions:max_width=4096,max_height=4096',
            ],
        ]);

        $avatar = $avatars->store(
            (int) $request->user()->getKey(),
            $request->file('avatar')
        );

        return response()->json([
            'message' => 'Foto de perfil atualizada.',
            'avatar' => $avatar,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function destroy(
        Request $request,
        ProfileAvatarService $avatars
    ): JsonResponse {
        $avatars->remove(
            (int) $request->user()->getKey()
        );

        return response()->json([
            'message' => 'Foto de perfil removida.',
            'avatar' => null,
        ])->header('Cache-Control', 'private, no-store');
    }
}
