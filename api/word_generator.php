<?php
// api/word_generator.php

function ensureDictionaryHintColumn($pdo) {
    static $checked = false;
    if ($checked) return;
    $checked = true;
    try {
        $cols = $pdo->query("SHOW COLUMNS FROM dictionary LIKE 'hint'")->fetchAll();
        if (empty($cols)) {
            $pdo->exec("ALTER TABLE dictionary ADD COLUMN hint VARCHAR(255) DEFAULT NULL");
        }
    } catch (Exception $e) {}
}

function autoReplenishDictionary($pdo, $lang) {
    ensureDictionaryHintColumn($pdo);

    // Check if we have enough unused words
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM dictionary WHERE language = ? AND used = 0");
    $stmt->execute([$lang]);
    $count = (int)$stmt->fetchColumn();
    
    if ($count >= 5) return; // Fast path: we have enough unused words locally!

    // Recycle already-used words in the local dictionary first (0ms network delay!)
    $stmtTotal = $pdo->prepare("SELECT COUNT(*) FROM dictionary WHERE language = ?");
    $stmtTotal->execute([$lang]);
    $totalInDb = (int)$stmtTotal->fetchColumn();

    if ($totalInDb >= 20) {
        $resetStmt = $pdo->prepare("UPDATE dictionary SET used = 0 WHERE language = ?");
        $resetStmt->execute([$lang]);
        return;
    }

    // Seed local curated dictionary if DB has very few words (still 0ms network delay!)
    $curatedPt = [
        ['CARRO', 'Veículo automotor de quatro rodas para transporte de passageiros.'],
        ['LIVRO', 'Conjunto de folhas impressas e encadernadas para leitura.'],
        ['PRAIA', 'Faixa de areia à beira do mar ou de um rio.'],
        ['NUVEM', 'Massa visível de gotículas de água suspensa na atmosfera.'],
        ['CHUVA', 'Precipitação de água em forma de gotas que caem das nuvens.'],
        ['TIGRE', 'Grande felino asiático de pelagem alaranjada com listras pretas.'],
        ['AGUIA', 'Ave de rapina diurna conhecida pela visão aguçada e voo alto.'],
        ['CAVALO', 'Mamífero quadrúpede domesticado usado para montaria e tração.'],
        ['JANELA', 'Abertura na parede de um edifício para entrada de luz e ar.'],
        ['CHAVE', 'Utensílio de metal usado para abrir ou fechar fechaduras.'],
        ['VIOLAO', 'Instrumento musical de cordas dedilhadas com caixa de ressonância.'],
        ['ESCOLA', 'Instituição destinada ao ensino e aprendizagem de alunos.'],
        ['JARDIM', 'Terreno onde se cultivam flores, plantas ornamentais e árvores.'],
        ['PONTE', 'Construção que liga dois pontos separados por um rio ou vale.'],
        ['RELOGIO', 'Instrumento utilizado para medir e indicar as horas do dia.'],
        ['ESPELHO', 'Superfície polida que reflete a luz e forma imagens.'],
        ['CASTELO', 'Edificação fortificada medieval, residência de reis ou nobres.'],
        ['FOGUETE', 'Veículo espacial impulsionado por motores de reação.'],
        ['BUSSOLA', 'Instrumento de navegação com agulha magnetizada que aponta o norte.'],
        ['VULCAO', 'Estrutura geológica por onde magma e gases são expelidos.'],
        ['PIRATA', 'Navegador que cruzava os mares para saquear embarcações.'],
        ['TESOURO', 'Conjunto de riquezas, moedas de ouro ou joias guardadas.'],
        ['OCEANO', 'Grande extensão de água salgada que cobre a maior parte da Terra.'],
        ['FLORESTA', 'Grande área coberta por alta densidade de árvores e vida silvestre.'],
        ['GUITARRA', 'Instrumento musical de cordas, muito usado no rock e blues.'],
        ['DIAMANTE', 'Pedra preciosa cristalina composta por carbono puro de alta dureza.'],
        ['LANTERNA', 'Aparelho portátil que emite foco de luz para iluminação.'],
        ['MOCHILA', 'Bolsa carregada nas costas por meio de duas alças.'],
        ['TECLADO', 'Conjunto de teclas usado para digitar ou tocar música.'],
        ['TROVAO', 'Estrondo sonoro produzido pela expansão do ar após um raio.']
    ];

    if ($lang === 'pt') {
        $ins = $pdo->prepare("INSERT IGNORE INTO dictionary (word, language, used, hint) VALUES (?, 'pt', 0, ?)");
        foreach ($curatedPt as $item) {
            $ins->execute([$item[0], $item[1]]);
        }
    }
}

function stripAccentsForHint($str) {
    $map = [
        'À'=>'A','Á'=>'A','Â'=>'A','Ã'=>'A','Ä'=>'A','Å'=>'A','Ç'=>'C','È'=>'E','É'=>'E','Ê'=>'E','Ë'=>'E',
        'Ì'=>'I','Í'=>'I','Î'=>'I','Ï'=>'I','Ñ'=>'N','Ò'=>'O','Ó'=>'O','Ô'=>'O','Õ'=>'O','Ö'=>'O','Ù'=>'U',
        'Ú'=>'U','Û'=>'U','Ü'=>'U','Ý'=>'Y','à'=>'a','á'=>'a','â'=>'a','ã'=>'a','ä'=>'a','å'=>'a','ç'=>'c',
        'è'=>'e','é'=>'e','ê'=>'e','ë'=>'e','ì'=>'i','í'=>'i','î'=>'i','ï'=>'i','ñ'=>'n','ò'=>'o','ó'=>'o',
        'ô'=>'o','õ'=>'o','ö'=>'o','ù'=>'u','ú'=>'u','û'=>'u','ü'=>'u','ý'=>'y','ÿ'=>'y'
    ];
    return strtr($str, $map);
}

function maskSecretWordInHint($title, $hint) {
    $lower = mb_strtolower($title, 'UTF-8');
    $noAcc = stripAccentsForHint($lower);
    $variants = [$lower, $noAcc];

    foreach ([$lower, $noAcc] as $base) {
        $variants[] = $base . 's';
        $variants[] = $base . 'es';
        $last = mb_substr($base, -1, 1, 'UTF-8');
        if ($last === 'o' || $last === 'a' || $last === 'e') {
            $stem = mb_substr($base, 0, -1, 'UTF-8');
            $variants[] = $stem . 'a';
            $variants[] = $stem . 'o';
            $variants[] = $stem . 'as';
            $variants[] = $stem . 'os';
        }
        if ($last === 'r') {
            $stem = mb_substr($base, 0, -1, 'UTF-8');
            $variants[] = $stem . 'ndo';
            $variants[] = $stem . 'do';
            $variants[] = $stem . 'da';
        }
    }

    $variants = array_unique(array_filter($variants, function($v) {
        return mb_strlen($v, 'UTF-8') >= 3;
    }));
    usort($variants, function($a, $b) {
        return mb_strlen($b, 'UTF-8') - mb_strlen($a, 'UTF-8');
    });

    if (!empty($variants)) {
        $escaped = array_map(function($v) { return preg_quote($v, '/'); }, $variants);
        $pattern = '/\b(' . implode('|', $escaped) . ')\b/iu';
        $hint = preg_replace($pattern, '_____', $hint);
    }

    // Fallback direct match for UTF-8 case-insensitive occurrences
    $hint = preg_replace('/' . preg_quote($lower, '/') . '/iu', '_____', $hint);
    if ($noAcc !== $lower) {
        $hint = preg_replace('/' . preg_quote($noAcc, '/') . '/iu', '_____', $hint);
    }
    return $hint;
}

function fetchQuickHint($lang, $title) {
    $hint = null;
    if ($lang === 'pt') {
        $dicUrl = "https://api.dicionario-aberto.net/word/" . urlencode(mb_strtolower($title, 'UTF-8'));
        $chDic = curl_init();
        curl_setopt($chDic, CURLOPT_URL, $dicUrl);
        curl_setopt($chDic, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($chDic, CURLOPT_CONNECTTIMEOUT_MS, 700);
        curl_setopt($chDic, CURLOPT_TIMEOUT_MS, 1000);
        $dicRes = curl_exec($chDic);
        curl_close($chDic);
        
        if ($dicRes) {
            $dicData = json_decode($dicRes, true);
            if (!empty($dicData) && isset($dicData[0]['xml'])) {
                if (preg_match_all('/<def>(.*?)<\/def>/s', $dicData[0]['xml'], $matches)) {
                    $badPrefixes = ['plural de', 'feminino de', 'masculino de', 'flexão de', 'o mesmo que', 'cf.', 'v. '];
                    foreach ($matches[1] as $rawDef) {
                        $def = strip_tags($rawDef);
                        $def = str_replace('_', '', $def);
                        foreach (explode("\n", trim($def)) as $line) {
                            $line = trim(preg_replace('/\s+/', ' ', $line));
                            if (mb_strlen($line, 'UTF-8') < 12) continue;
                            $low = mb_strtolower($line, 'UTF-8');
                            $isBad = false;
                            foreach ($badPrefixes as $bp) {
                                if (mb_strpos($low, $bp, 0, 'UTF-8') === 0) {
                                    $isBad = true;
                                    break;
                                }
                            }
                            if (!$isBad) {
                                $hint = $line;
                                break 2;
                            }
                        }
                    }
                }
            }
        }
    } else if ($lang === 'en' || $lang === 'es') {
        $dicUrl = "https://api.dictionaryapi.dev/api/v2/entries/{$lang}/" . urlencode(mb_strtolower($title, 'UTF-8'));
        $chDic = curl_init();
        curl_setopt($chDic, CURLOPT_URL, $dicUrl);
        curl_setopt($chDic, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($chDic, CURLOPT_CONNECTTIMEOUT_MS, 700);
        curl_setopt($chDic, CURLOPT_TIMEOUT_MS, 1000);
        $dicRes = curl_exec($chDic);
        curl_close($chDic);
        
        if ($dicRes) {
            $dicData = json_decode($dicRes, true);
            if (isset($dicData[0]['meanings'][0]['definitions'][0]['definition'])) {
                $hint = $dicData[0]['meanings'][0]['definitions'][0]['definition'];
            }
        }
        if (!$hint) {
            $freeUrl = "https://freedictionaryapi.com/api/v1/entries/{$lang}/" . urlencode(mb_strtolower($title, 'UTF-8'));
            $chFree = curl_init();
            curl_setopt($chFree, CURLOPT_URL, $freeUrl);
            curl_setopt($chFree, CURLOPT_RETURNTRANSFER, 1);
            curl_setopt($chFree, CURLOPT_CONNECTTIMEOUT_MS, 700);
            curl_setopt($chFree, CURLOPT_TIMEOUT_MS, 1000);
            $freeRes = curl_exec($chFree);
            curl_close($chFree);
            if ($freeRes) {
                $freeData = json_decode($freeRes, true);
                if (isset($freeData['entries'][0]['senses'][0]['definition'])) {
                    $hint = $freeData['entries'][0]['senses'][0]['definition'];
                }
            }
        }
    }
    return $hint;
}

function generateDailyWords($pdo, $lang, $count = 7, $markUsed = true) {
    ensureDictionaryHintColumn($pdo);

    // 1. Replenish / recycle dictionary locally (instantaneous!)
    autoReplenishDictionary($pdo, $lang);
    
    $words = [];
    
    // Prefer words that already have a cached hint first for 0ms latency
    $whereUsed = $markUsed ? "AND used = 0" : "";
    $stmt = $pdo->prepare("SELECT id, word, hint FROM dictionary WHERE language = ? {$whereUsed} ORDER BY (hint IS NOT NULL AND hint != '') DESC, RAND() LIMIT " . (int)$count);
    $stmt->execute([$lang]);
    $results = $stmt->fetchAll();
    
    $idsToMarkUsed = [];
    
    foreach ($results as $row) {
        $title = $row['word'];
        
        // Fix CP850/CP437 double encoding (e.g., ON├çA instead of ONÇA)
        if (strpos($title, '├') !== false || strpos($title, 'Ã') !== false) {
            $fixed = mb_convert_encoding($title, 'CP850', 'UTF-8');
            if ($fixed && mb_check_encoding($fixed, 'UTF-8')) {
                $title = $fixed;
            }
        }
        
        $idsToMarkUsed[] = $row['id'];
        $hint = !empty($row['hint']) ? $row['hint'] : null;
        
        // Only query external API with a strict 1.0s max budget if hint is not cached in DB
        if (!$hint) {
            $hint = fetchQuickHint($lang, $title);
        }
        
        if (!$hint) {
            $len = mb_strlen($title, 'UTF-8');
            $firstChar = mb_substr(mb_strtoupper($title, 'UTF-8'), 0, 1, 'UTF-8');
            $hint = ($lang === 'en')
                ? "Word with {$len} letters starting with '{$firstChar}'."
                : (($lang === 'es')
                    ? "Palabra de {$len} letras que empieza con '{$firstChar}'."
                    : "Palavra de {$len} letras que começa com '{$firstChar}'.");
        }
        
        // Hide the secret word (UTF-8, unaccented, and simple inflections)
        $hint = maskSecretWordInHint($title, $hint);
        
        // Truncate to a reasonable length
        if (mb_strlen($hint, 'UTF-8') > 150) {
            $hint = mb_substr($hint, 0, 147, 'UTF-8') . '...';
        }
        
        $finalHint = mb_substr($hint, 0, 255, 'UTF-8');

        // Cache the resolved hint back to the dictionary table so future matches are 0ms!
        if (empty($row['hint'])) {
            try {
                $cacheStmt = $pdo->prepare("UPDATE dictionary SET hint = ? WHERE id = ?");
                $cacheStmt->execute([$finalHint, $row['id']]);
            } catch (Exception $e) {}
        }
        
        $words[] = [
            'word' => mb_strtoupper($title, 'UTF-8'),
            'hint' => $finalHint
        ];
    }
    
    // Mark as used only when requested (e.g., daily words / rooms, not extra ad words)
    if ($markUsed && !empty($idsToMarkUsed)) {
        $placeholders = implode(',', array_fill(0, count($idsToMarkUsed), '?'));
        $updateStmt = $pdo->prepare("UPDATE dictionary SET used = 1 WHERE id IN ($placeholders)");
        $updateStmt->execute($idsToMarkUsed);
    }
    
    // Fallback localized
    $fallbacks = [
        'pt' => ['PLANETA', 'COMETA', 'GALAXIA', 'ESTRELA', 'SISTEMA', 'QUASAR', 'BURACO'],
        'en' => ['PLANET', 'COMET', 'GALAXY', 'STAR', 'SYSTEM', 'QUASAR', 'HOLE'],
        'es' => ['PLANETA', 'COMETA', 'GALAXIA', 'ESTRELLA', 'SISTEMA', 'CUASAR', 'AGUJERO']
    ];
    
    $fallbackArr = isset($fallbacks[$lang]) ? $fallbacks[$lang] : $fallbacks['en'];
    $fallbackHint = ($lang === 'en') ? 'Extra word' : (($lang === 'es') ? 'Palabra extra' : 'Palavra extra');
    
    while(count($words) < $count) {
        $words[] = ['word' => $fallbackArr[array_rand($fallbackArr)], 'hint' => $fallbackHint];
    }
    
    return $words;
}
?>
