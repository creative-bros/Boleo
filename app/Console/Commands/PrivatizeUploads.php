<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class PrivatizeUploads extends Command
{
    protected $signature = 'security:privatize-uploads';

    protected $description = 'Remove public storage access and move legacy uploads into private storage';

    public function handle(): int
    {
        $link = public_path('storage');
        if (is_link($link)) {
            if (! unlink($link)) {
                throw new RuntimeException('No se pudo retirar el enlace público de archivos.');
            }
        } elseif (file_exists($link)) {
            throw new RuntimeException('public/storage debe retirarse del directorio web antes de arrancar.');
        }

        $source = Storage::disk('public');
        $target = Storage::disk('documents');
        if (realpath($source->path('')) !== false && realpath($source->path('')) === realpath($target->path(''))) {
            throw new RuntimeException('Los documentos privados no pueden compartir la raíz pública.');
        }
        $count = 0;
        foreach ($source->allFiles() as $path) {
            if (! $target->exists($path)) {
                $stream = $source->readStream($path);
                if (! is_resource($stream)) {
                    throw new RuntimeException('No se pudo leer un archivo heredado.');
                }
                try {
                    $target->writeStream($path, $stream);
                } finally {
                    fclose($stream);
                }
            }
            $originalHash = hash_file('sha256', $source->path($path));
            $privateHash = hash_file('sha256', $target->path($path));
            if (! is_string($originalHash) || ! is_string($privateHash) || $originalHash !== $privateHash) {
                throw new RuntimeException('Conflicto al migrar un archivo; se conserva el original.');
            }
            if (! $source->delete($path)) {
                throw new RuntimeException('No se pudo retirar un archivo de almacenamiento público.');
            }
            $count++;
        }
        $this->info("Archivos trasladados a almacenamiento privado: {$count}.");

        return self::SUCCESS;
    }
}
