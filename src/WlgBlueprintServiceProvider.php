<?php

namespace Wlg\Blueprint;

use Illuminate\Support\ServiceProvider;
use Blueprint\Blueprint;

class WlgBlueprintServiceProvider extends ServiceProvider
{
    public function boot()
    {
        // Pastikan package Laravel Blueprint tersedia di container
        if ($this->app->bound(Blueprint::class)) {
            $blueprint = $this->app->make(Blueprint::class);

            // 1. Mendaftarkan Custom Lexers
            // Lexer bertugas membaca dan memparsing bagian 'filament' dan 'folio' dari draft.yaml
            $blueprint->registerLexer(new Lexers\FilamentLexer());
            $blueprint->registerLexer(new Lexers\FolioLexer());

            // 2. Mendaftarkan Custom Generators
            // Generator bertugas membaca hasil Lexer dan men-generate file fisik (.php/.blade.php)
            $blueprint->registerGenerator(new Generators\FilamentGenerator($this->app['files']));
            $blueprint->registerGenerator(new Generators\FolioGenerator($this->app['files']));
        }
        
        // Mem-publish stubs jika user ingin meng-override stubs bawaan kita
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__ . '/../stubs' => base_path('stubs/wlg-blueprint'),
            ], 'wlg-blueprint-stubs');
        }
    }

    public function register()
    {
        //
    }
}
