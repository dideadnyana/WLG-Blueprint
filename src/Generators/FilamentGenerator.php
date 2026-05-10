<?php

namespace Wlg\Blueprint\Generators;

use Blueprint\Contracts\Generator;
use Blueprint\Tree;
use Illuminate\Filesystem\Filesystem;

class FilamentGenerator implements Generator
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

        // Cek apakah ada konfigurasi filament di registry (hasil dari FilamentLexer)
        if (!isset($registry['filament']) || empty($registry['filament'])) {
            return $output;
        }

        $filamentConfig = $registry['filament'];
        $models = $tree->models(); // Mengambil daftar semua model yang di-generate blueprint

        // 0. GENERATE CUSTOM MIGRATIONS (Append Columns)
        if (isset($filamentConfig['append_columns'])) {
            foreach ($filamentConfig['append_columns'] as $table => $columns) {
                $tableName = \Illuminate\Support\Str::snake(\Illuminate\Support\Str::plural($table));
                $migrationName = "add_columns_to_{$tableName}_table";
                
                // Cari jika migration ini sudah ada agar tidak duplikat saat dijalankan ulang
                $existing = collect($this->files->files(base_path('database/migrations')))
                    ->first(fn($file) => str_contains($file->getFilename(), $migrationName));
                
                if (!$existing) {
                    $fileName = date('Y_m_d_His') . "_{$migrationName}.php";
                    $path = base_path("database/migrations/{$fileName}");
                    
                    $schemaLines = "";
                    $dropLines = "";
                    foreach ($columns as $column => $definition) {
                        $parts = explode(' ', $definition);
                        $type = array_shift($parts);
                        $modifiers = '';
                        foreach ($parts as $part) {
                            if ($part === 'unique') $modifiers .= '->unique()';
                            if ($part === 'nullable') $modifiers .= '->nullable()';
                            if ($part === 'index') $modifiers .= '->index()';
                            if (str_starts_with($part, 'default:')) $modifiers .= "->default('" . substr($part, 8) . "')";
                        }
                        $schemaLines .= "            \$table->{$type}('{$column}'){$modifiers};\n";
                        $dropLines .= "            \$table->dropColumn('{$column}');\n";
                    }
                    
                    $stub = "<?php\n\nuse Illuminate\Database\Migrations\Migration;\nuse Illuminate\Database\Schema\Blueprint;\nuse Illuminate\Support\Facades\Schema;\n\nreturn new class extends Migration\n{\n    public function up(): void\n    {\n        Schema::table('{$tableName}', function (Blueprint \$table) {\n{$schemaLines}        });\n    }\n\n    public function down(): void\n    {\n        Schema::table('{$tableName}', function (Blueprint \$table) {\n{$dropLines}        });\n    }\n};\n";
                    
                    if (!$this->files->exists(dirname($path))) {
                        $this->files->makeDirectory(dirname($path), 0755, true);
                    }
                    $this->files->put($path, $stub);
                    $output['created'][] = ['Migration (Append)', "database/migrations/{$fileName}"];
                }
            }
        }

        // 1. Generate Custom Login jika didefinisikan
        if (isset($filamentConfig['panels']['admin']['login_type']) && $filamentConfig['panels']['admin']['login_type'] === 'username') {
            $path = base_path('app/Filament/Pages/Auth/Login.php');
            if (!$this->files->exists(dirname($path))) {
                $this->files->makeDirectory(dirname($path), 0755, true);
            }
            $this->files->put($path, $this->files->get(__DIR__ . '/../../stubs/filament/login.stub'));
            $output['created'][] = ['Custom Login', 'app/Filament/Pages/Auth/Login.php'];
        }

        // 2. Loop setiap Model untuk men-generate Resource
        $modelNames = [];
        foreach ($models as $model) {
            $modelNames[] = $model->name();
        }

        // Kumpulkan juga model dari definisi navigation_groups di panels
        foreach ($filamentConfig['panels'] ?? [] as $pConfig) {
            foreach ($pConfig['navigation_groups'] ?? [] as $modelsInGroup) {
                if (is_array($modelsInGroup)) {
                    foreach ($modelsInGroup as $mName) {
                        if (!in_array($mName, $modelNames)) {
                            $modelNames[] = $mName;
                        }
                    }
                }
            }
        }

        // Kumpulkan juga model dari definisi custom resources
        foreach (array_keys($filamentConfig['resources']['custom'] ?? []) as $customModel) {
            if (!in_array($customModel, $modelNames)) {
                $modelNames[] = $customModel;
            }
        }

        // 1.5 Auto-Migrate Database
        // Jalankan migrate agar tabel dan kolom (termasuk hasil append) tersedia di DB
        // Hal ini Wajib agar flag --generate pada Filament bisa membaca schema secara akurat.
        try {
            \Illuminate\Support\Facades\Artisan::call('migrate');
        } catch (\Exception $e) {
            // Abaikan error jika database belum siap, agar proses build tidak terhenti sepenuhnya
        }

        foreach ($modelNames as $modelName) {
            $resourceName = $modelName . 'Resource';
            
            // Cek pengecualian (except)
            $excepts = (array) ($filamentConfig['resources']['global']['except'] ?? []);
            if (in_array($modelName, $excepts)) {
                continue;
            }

            // Ambil kustomisasi manual dari draft.yaml
            $custom = $filamentConfig['resources']['custom'][$modelName] ?? [];

            // Cari panel dan grup navigasi model ini dari hierarki panel
            $navGroup = null;
            $assignedPanel = $filamentConfig['resources']['global']['default_panel'] ?? 'admin';
            
            foreach ($filamentConfig['panels'] ?? [] as $pName => $pConfig) {
                if (isset($pConfig['navigation_groups'])) {
                    foreach ($pConfig['navigation_groups'] as $gName => $modelsInGroup) {
                        if (is_array($modelsInGroup) && in_array($modelName, $modelsInGroup)) {
                            $navGroup = $gName;
                            $assignedPanel = $pName;
                            break 2;
                        }
                    }
                }
            }

            // Prioritaskan kustomisasi 'custom' jika didefinisikan secara eksplisit
            $assignedPanel = $custom['panel'] ?? $assignedPanel;
            $navGroup = $custom['navigation_group'] ?? $navGroup;

            // Memanggil perintah bawaan Filament v5
            $commandParameters = [
                'model' => $modelName,
                '--generate' => true,
                '--panel' => $assignedPanel,
                '--no-interaction' => true,
            ];

            if (isset($custom['simple']) && $custom['simple']) {
                $commandParameters['--simple'] = true;
            }

            // Jalankan command make:filament-resource milik Filament v5
            \Illuminate\Support\Facades\Artisan::call('make:filament-resource', $commandParameters);

            // --- POST-GENERATION MODIFICATION ---
            // Kita akan mencari file Resource yang baru saja dibuat oleh command, lalu me-replace isinya
            $resourceClass = $modelName . 'Resource';
            $pluralDir = \Illuminate\Support\Str::plural($modelName);
            
            // Mencari lokasi file Resource. Filament menempatkannya sesuai Panel (misal: Admin/Resources/)
            $panelDir = \Illuminate\Support\Str::studly($assignedPanel);
            
            $pathsToCheck = [
                // Prioritas 1: Di dalam direktori Panel spesifik
                base_path("app/Filament/{$panelDir}/Resources/{$resourceClass}/{$resourceClass}.php"),
                base_path("app/Filament/{$panelDir}/Resources/{$pluralDir}/{$resourceClass}.php"),
                base_path("app/Filament/{$panelDir}/Resources/{$resourceClass}.php"),
                // Prioritas 2: Fallback ke direktori standar (jika tidak menggunakan sub-panel)
                base_path("app/Filament/Resources/{$resourceClass}/{$resourceClass}.php"),
                base_path("app/Filament/Resources/{$pluralDir}/{$resourceClass}.php"),
                base_path("app/Filament/Resources/{$resourceClass}.php"),
            ];

            $resourcePath = null;
            foreach ($pathsToCheck as $path) {
                if ($this->files->exists($path)) {
                    $resourcePath = $path;
                    $relativePath = str_replace(base_path() . '/', '', $path);
                    $output['created'][] = ['Filament Resource', $relativePath];
                    break;
                }
            }

            // Jika file ditemukan, inject Navigation Group dan Icon
            if ($resourcePath) {
                $content = $this->files->get($resourcePath);
                
                $navGroup = $custom['navigation_group'] ?? null;
                $navIcon = $custom['icon'] ?? null;
                $injections = "";
                
                if ($navIcon) {
                    // BUGFIX: Hapus semua deklarasi $navigationIcon yang sudah ada (auto-generated oleh Filament)
                    // agar tidak terjadi FatalError "Cannot redeclare $navigationIcon"
                    $content = preg_replace('/\n\s+protected static (?:\?string|string\|BackedEnum\|null) \$navigationIcon\s*=\s*[^;]+;/', '', $content);

                    if (str_contains($navIcon, 'Heroicon::')) {
                        // Tambahkan use statement jika belum ada
                        if (!str_contains($content, 'use Filament\Support\Icons\Heroicon;')) {
                            $content = preg_replace('/(use Filament\\\\Resources\\\\Resource;)/', "$1\nuse Filament\Support\Icons\Heroicon;\nuse BackedEnum;", $content);
                        }
                        $injections .= "\n    protected static string|BackedEnum|null \$navigationIcon = {$navIcon};\n";
                    } else {
                        $injections .= "\n    protected static BackedEnum|string|null \$navigationIcon = '{$navIcon}';\n";
                    }
                }
                
                if ($navGroup) {
                    // Hapus juga navigationGroup yang mungkin sudah ada agar tidak duplikat
                    $content = preg_replace('/\n\s+protected static (?:\\\\UnitEnum\|string\|null|\?string) \$navigationGroup\s*=\s*[^;]+;/', '', $content);
                    $injections .= "\n    protected static \UnitEnum|string|null \$navigationGroup = '{$navGroup}';\n";
                }
                
                if (!empty($injections)) {
                    // Cari properti $model dan inject tepat di bawahnya
                    $content = preg_replace(
                        '/(protected static \?string \$model = [a-zA-Z0-9_\\\:]+;)/',
                        "$1\n{$injections}",
                        $content
                    );
                    $this->files->put($resourcePath, $content);
                }
            }
        }
        
        // --- 3. MODIFIKASI PANEL PROVIDER ---
        $panels = $filamentConfig['panels'] ?? ['admin' => []]; // Ambil dari config, atau default ke admin
        
        foreach ($panels as $panelName => $panelConfig) {
            // Mengubah nama panel menjadi format class (test -> TestPanelProvider)
            $providerName = \Illuminate\Support\Str::studly($panelName) . 'PanelProvider';
            $panelProviderPath = base_path("app/Providers/Filament/{$providerName}.php");
            
            if ($this->files->exists($panelProviderPath)) {
                $panelContent = $this->files->get($panelProviderPath);
                $panelModified = false;

                // A. Inject Custom Login per panel
                if (isset($panelConfig['login_type']) && $panelConfig['login_type'] === 'username') {
                    if (!str_contains($panelContent, '->login(\App\Filament\Pages\Auth\Login::class)')) {
                        // Cari ->path() dan inject di bawahnya
                        $panelContent = preg_replace('/(->path\([^)]+\))/', "$1\n            ->login(\App\Filament\Pages\Auth\Login::class)\n            ->sidebarCollapsibleOnDesktop()", $panelContent);
                        $panelModified = true;
                    }
                }

                // B. Inject Navigation Groups spesifik untuk panel ini
                $allGroups = [];
                foreach ($filamentConfig['resources']['custom'] ?? [] as $modelCfg) {
                    // Hanya masukkan grup jika resource ditugaskan ke panel ini (default: admin)
                    $resourcePanel = $modelCfg['panel'] ?? 'admin';
                    if ($resourcePanel === $panelName && isset($modelCfg['navigation_group'])) {
                        $allGroups[] = $modelCfg['navigation_group'];
                    }
                }
                $allGroups = array_unique($allGroups);

                if (!empty($allGroups) && !str_contains($panelContent, '->navigationGroups(')) {
                    $groupsString = "->navigationGroups([\n";
                    foreach ($allGroups as $group) {
                        $groupsString .= "                '{$group}',\n";
                    }
                    $groupsString .= "            ])";

                    // Inject sebelum authMiddleware
                    $panelContent = preg_replace('/(->authMiddleware\(\[)/', "{$groupsString}\n            $1", $panelContent);
                    $panelModified = true;
                }

                if ($panelModified) {
                    $this->files->put($panelProviderPath, $panelContent);
                    $output['updated'][] = ['Panel Provider', "app/Providers/Filament/{$providerName}.php"];
                }
            }
        }

        return $output;
    }

    public function types(): array
    {
        return ['filament'];
    }
}
