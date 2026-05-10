<?php

namespace Wlg\Blueprint\Lexers;

use Blueprint\Contracts\Lexer;

class FolioLexer implements Lexer
{
    public function analyze(array $tokens): array
    {
        $registry = [
            'folio' => []
        ];

        if (empty($tokens['folio'])) {
            return $registry;
        }

        $registry['folio'] = $tokens['folio'];

        return $registry;
    }
}
