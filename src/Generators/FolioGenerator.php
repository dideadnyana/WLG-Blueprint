<?php

namespace Wlg\Blueprint\Generators;

use Blueprint\Contracts\Generator;
use Blueprint\Tree;
use Illuminate\Filesystem\Filesystem;

class FolioGenerator implements Generator
{
    protected Filesystem $files;

    public function __construct(Filesystem $files)
    {
        $this->files = $files;
    }

    public function output(Tree $tree): array
    {
        $output = [];
        $registry = $tree->toArray();

        if (!isset($registry['folio']) || empty($registry['folio'])) {
            return $output;
        }

        $folioConfig = $registry['folio'];

        $globalLayout = $folioConfig['layout'] ?? 'app';
        $pages = $folioConfig['pages'] ?? [];

        foreach ($pages as $path => $page) {
            $isVolt = $page['volt'] ?? false;
            $layout = $page['layout'] ?? $globalLayout;

            // Mengubah dot notation menjadi direktori (contoh: products.[Product] -> products/[Product])
            $filePath = str_replace('.', '/', $path) . '.blade.php';

            // Menentukan stub yang dipakai (Volt vs standard Blade)
            if ($isVolt) {
                $stub = $this->files->get(__DIR__ . '/../../stubs/folio/volt.stub');
            } else {
                $stub = $this->files->get(__DIR__ . '/../../stubs/folio/blade.stub');
            }

            // Replace variabel di dalam stub
            $stub = str_replace(['{{ layout }}', '{{ path }}'], [$layout, $path], $stub);
            
            // Folio pages secara default diletakkan di resources/views/pages/
            $fullPath = base_path("resources/views/pages/{$filePath}");
            if (!$this->files->exists(dirname($fullPath))) {
                $this->files->makeDirectory(dirname($fullPath), 0755, true);
            }
            $this->files->put($fullPath, $stub);
            $output['created'][] = ['Folio Page', "resources/views/pages/{$filePath}"];
        }
        
        return $output;
    }

    public function types(): array
    {
        return ['folio'];
    }
}
