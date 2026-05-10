<?php

namespace Wlg\Blueprint\Lexers;

use Blueprint\Contracts\Lexer;

class FilamentLexer implements Lexer
{
    public function analyze(array $tokens): array
    {
        $registry = [
            'filament' => []
        ];

        // Jika tidak ada blok 'filament' di draft.yaml, kembalikan kosong
        if (empty($tokens['filament'])) {
            return $registry;
        }

        // Parsing dan menyimpan konfigurasi filament ke dalam registry Blueprint
        $registry['filament'] = $tokens['filament'];

        return $registry;
    }
}
