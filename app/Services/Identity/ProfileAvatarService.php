<?php

namespace App\Services\Identity;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProfileAvatarService
{
    public function store(int $matricula, UploadedFile $file): string
    {
        $path = $file->getRealPath();
        $info = $path ? @getimagesize($path) : false;

        if (
            ! $info
            || ! in_array($info[2], [
                IMAGETYPE_JPEG,
                IMAGETYPE_PNG,
                IMAGETYPE_GIF,
            ], true)
            || $info[0] < 1
            || $info[1] < 1
            || $info[0] > 4096
            || $info[1] > 4096
            || $info[0] * $info[1] > 12000000
            || $file->getSize() > 2097152
        ) {
            throw ValidationException::withMessages([
                'avatar' => 'Imagem invalida ou acima dos limites permitidos.',
            ]);
        }

        $source = match ($info[2]) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($path),
            IMAGETYPE_PNG => @imagecreatefrompng($path),
            IMAGETYPE_GIF => @imagecreatefromgif($path),
        };

        if (! $source) {
            throw ValidationException::withMessages([
                'avatar' => 'Nao foi possivel processar a imagem.',
            ]);
        }

        $scale = min(1, 256 / $info[0], 256 / $info[1]);
        $width = max(1, (int) round($info[0] * $scale));
        $height = max(1, (int) round($info[1] * $scale));

        $target = imagecreatetruecolor($width, $height);

        imagealphablending($target, false);
        imagesavealpha($target, true);

        $transparent = imagecolorallocatealpha($target, 0, 0, 0, 127);
        imagefill($target, 0, 0, $transparent);

        imagecopyresampled(
            $target,
            $source,
            0,
            0,
            0,
            0,
            $width,
            $height,
            $info[0],
            $info[1]
        );

        ob_start();

        try {
            $success = imagepng($target, null, 6);
            $binary = ob_get_contents();
        } finally {
            ob_end_clean();
        }

        if (! $success || ! $binary) {
            throw ValidationException::withMessages([
                'avatar' => 'Nao foi possivel salvar a imagem.',
            ]);
        }

        $encoded = base64_encode($binary);

        DB::table('funcionario_avatars')->upsert(
            [[
                'matricula_funcionario' => $matricula,
                'mime_type' => 'image/png',
                'image_data' => $encoded,
                'created_at' => now(),
                'updated_at' => now(),
            ]],
            ['matricula_funcionario'],
            ['mime_type', 'image_data', 'updated_at']
        );

        return 'data:image/png;base64,'.$encoded;
    }

    public function get(int $matricula): ?string
    {
        $avatar = DB::table('funcionario_avatars')
            ->where('matricula_funcionario', $matricula)
            ->value('image_data');

        return $avatar === null
            ? null
            : 'data:image/png;base64,'.$avatar;
    }

    public function remove(int $matricula): void
    {
        DB::table('funcionario_avatars')
            ->where('matricula_funcionario', $matricula)
            ->delete();
    }
}
