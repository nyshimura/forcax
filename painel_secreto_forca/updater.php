<?php
session_start();
header('X-Robots-Tag: noindex, nofollow, noarchive, nosnippet', true);
header('Referrer-Policy: no-referrer', true);
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0', true);
header('X-Frame-Options: DENY', true);

if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
    header('Location: login.php');
    exit;
}

require_once '../api/db.php';
if ($conn->connect_error) {
    die("Connection failed: " . $conn->connect_error);
}

$rootDir = realpath(__DIR__ . '/..');
$currentAdminFolder = basename(__DIR__);
$versionFile = $rootDir . DIRECTORY_SEPARATOR . 'version.json';
$localVersionData = file_exists($versionFile) ? (json_decode(file_get_contents($versionFile), true) ?: []) : [];

$repo = $localVersionData['repo'] ?? 'nyshimura/forcax';
$branch = $localVersionData['branch'] ?? 'main';

function getSetting($conn, $key, $default = '') {
    $stmt = $conn->prepare("SELECT setting_value FROM settings WHERE setting_key = ?");
    $stmt->bind_param("s", $key);
    $stmt->execute();
    $res = $stmt->get_result()->fetch_assoc();
    return $res ? (string)$res['setting_value'] : $default;
}

function setSetting($conn, $key, $value) {
    $stmt = $conn->prepare("INSERT INTO settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
    $stmt->bind_param("ss", $key, $value);
    $stmt->execute();
}

function githubFetch($url) {
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 15);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'User-Agent: Forcax-Updater/1.0',
        'Accept: application/vnd.github.v3+json'
    ]);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    return ['code' => $code, 'body' => $body, 'error' => $err];
}

function isProtectedPath($path) {
    $protectedExact = ['api/db.php', '.htaccess', '.gitignore', 'README.md', 'forca.sql'];
    if (in_array($path, $protectedExact, true)) return true;
    if (strpos($path, 'uploads/') === 0) return true;
    if (strpos($path, 'screenshots/') === 0) return true;
    if (strpos($path, 'sql/seed_') === 0) return true;
    if (strpos($path, '.git') === 0) return true;
    return false;
}

function mapTargetPath($repoPath, $rootDir, $currentAdminFolder) {
    if (strpos($repoPath, 'painel_secreto_forca/') === 0) {
        $rel = substr($repoPath, strlen('painel_secreto_forca/'));
        return $rootDir . DIRECTORY_SEPARATOR . $currentAdminFolder . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
    }
    return $rootDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $repoPath);
}

$localSha = getSetting($conn, 'github_last_sha', '');
$appliedMigrationsRaw = getSetting($conn, 'applied_migrations', '[]');
$appliedMigrations = json_decode($appliedMigrationsRaw, true);
if (!is_array($appliedMigrations)) $appliedMigrations = [];

$logs = [];
$errorMsg = '';
$successMsg = '';

// Handle applying selected updates
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if ($_POST['action'] === 'apply_files') {
        $selectedFiles = $_POST['files'] ?? [];
        $targetSha = trim($_POST['remote_sha'] ?? '');
        $updatedCount = 0;
        $failedCount = 0;

        foreach ($selectedFiles as $repoPath) {
            $repoPath = ltrim(str_replace('..', '', $repoPath), '/');
            if (empty($repoPath)) continue;

            $rawUrl = "https://raw.githubusercontent.com/{$repo}/{$branch}/" . implode('/', array_map('rawurlencode', explode('/', $repoPath)));
            $res = githubFetch($rawUrl);
            if ($res['code'] === 200 && $res['body'] !== false) {
                $dest = mapTargetPath($repoPath, $rootDir, $currentAdminFolder);
                $destDir = dirname($dest);
                if (!is_dir($destDir)) @mkdir($destDir, 0755, true);
                if (@file_put_contents($dest, $res['body']) !== false) {
                    $updatedCount++;
                    $logs[] = "✅ Atualizado: {$repoPath}";
                } else {
                    $failedCount++;
                    $logs[] = "❌ Erro de permissão ao gravar: {$repoPath}";
                }
            } else {
                $failedCount++;
                $logs[] = "❌ Falha ao baixar {$repoPath} (HTTP {$res['code']})";
            }
        }

        if ($updatedCount > 0 && $failedCount === 0 && !empty($targetSha)) {
            setSetting($conn, 'github_last_sha', $targetSha);
            $localSha = $targetSha;
        }
        if ($updatedCount > 0) {
            $successMsg = "{$updatedCount} arquivo(s) atualizado(s) com sucesso!";
            if ($failedCount > 0) $errorMsg = "{$failedCount} arquivo(s) falharam.";
        } else if ($failedCount > 0) {
            $errorMsg = "Nenhum arquivo pôde ser atualizado.";
        }
    } else if ($_POST['action'] === 'run_migrations') {
        $sqlFiles = $_POST['migrations'] ?? [];
        $ran = 0;
        foreach ($sqlFiles as $fileName) {
            $fileName = basename($fileName);
            $fullPath = $rootDir . DIRECTORY_SEPARATOR . 'sql' . DIRECTORY_SEPARATOR . 'updates' . DIRECTORY_SEPARATOR . $fileName;
            if (!file_exists($fullPath)) continue;
            $sqlContent = file_get_contents($fullPath);
            if ($conn->multi_query($sqlContent)) {
                do {
                    if ($r = $conn->store_result()) $r->free();
                } while ($conn->more_results() && $conn->next_result());
                if ($conn->errno) {
                    $logs[] = "❌ Erro SQL em {$fileName}: " . $conn->error;
                    $errorMsg = "Erro ao executar migração {$fileName}.";
                } else {
                    if (!in_array($fileName, $appliedMigrations, true)) {
                        $appliedMigrations[] = $fileName;
                    }
                    $ran++;
                    $logs[] = "✅ Migração aplicada: {$fileName}";
                }
            } else {
                $logs[] = "❌ Erro SQL em {$fileName}: " . $conn->error;
                $errorMsg = "Erro ao executar migração {$fileName}.";
            }
        }
        setSetting($conn, 'applied_migrations', json_encode(array_values(array_unique($appliedMigrations))));
        if ($ran > 0 && empty($errorMsg)) {
            $successMsg = "{$ran} atualização(ões) de banco aplicada(s) com sucesso!";
        }
    }
}

// Reload local version after potential update
$localVersionData = file_exists($versionFile) ? (json_decode(file_get_contents($versionFile), true) ?: []) : [];

// Check GitHub remote status
$remoteInfo = null;
$remoteVersionData = null;
$changedFiles = [];
$compareMode = 'none';

$commitRes = githubFetch("https://api.github.com/repos/{$repo}/commits/{$branch}");
if ($commitRes['code'] === 200) {
    $commitJson = json_decode($commitRes['body'], true);
    $remoteSha = $commitJson['sha'] ?? '';
    $remoteInfo = [
        'sha' => $remoteSha,
        'short_sha' => substr($remoteSha, 0, 7),
        'message' => $commitJson['commit']['message'] ?? '',
        'date' => $commitJson['commit']['committer']['date'] ?? ''
    ];

    $verRes = githubFetch("https://raw.githubusercontent.com/{$repo}/{$branch}/version.json?t=" . time());
    if ($verRes['code'] === 200) {
        $remoteVersionData = json_decode($verRes['body'], true);
    }

    if (!empty($remoteSha)) {
        if (!empty($localSha) && $localSha !== $remoteSha) {
            $cmpRes = githubFetch("https://api.github.com/repos/{$repo}/compare/{$localSha}...{$remoteSha}");
            if ($cmpRes['code'] === 200) {
                $cmpJson = json_decode($cmpRes['body'], true);
                if (!empty($cmpJson['files'])) {
                    $compareMode = 'diff';
                    foreach ($cmpJson['files'] as $f) {
                        if (($f['status'] ?? '') === 'removed') continue;
                        $changedFiles[] = [
                            'path' => $f['filename'],
                            'status' => $f['status'] ?? 'modified',
                            'protected' => isProtectedPath($f['filename'])
                        ];
                    }
                }
            }
        } else if (empty($localSha)) {
            // First sync: fetch tree so admin can sync core files and record baseline SHA
            $treeRes = githubFetch("https://api.github.com/repos/{$repo}/git/trees/{$remoteSha}?recursive=1");
            if ($treeRes['code'] === 200) {
                $treeJson = json_decode($treeRes['body'], true);
                $compareMode = 'initial';
                foreach (($treeJson['tree'] ?? []) as $item) {
                    if (($item['type'] ?? '') !== 'blob') continue;
                    $p = $item['path'];
                    $changedFiles[] = [
                        'path' => $p,
                        'status' => 'sync',
                        'protected' => isProtectedPath($p)
                    ];
                }
            }
        }
    }
} else {
    $errorMsg = $errorMsg ?: "Não foi possível consultar o GitHub (HTTP {$commitRes['code']}).";
}

// Scan local sql/updates/*.sql for pending DB migrations
$updatesDir = $rootDir . DIRECTORY_SEPARATOR . 'sql' . DIRECTORY_SEPARATOR . 'updates';
$pendingMigrations = [];
if (is_dir($updatesDir)) {
    foreach (glob($updatesDir . DIRECTORY_SEPARATOR . '*.sql') as $sqlPath) {
        $fname = basename($sqlPath);
        if (!in_array($fname, $appliedMigrations, true)) {
            $pendingMigrations[] = $fname;
        }
    }
    sort($pendingMigrations);
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="robots" content="noindex, nofollow, noarchive, nosnippet">
    <title>Atualizador GitHub - Forcax Admin</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
</head>
<body class="bg-[#121213] text-white min-h-screen p-4 md:p-8">
    <div class="max-w-5xl mx-auto space-y-6">
        <div class="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-4 bg-[#1e1e1e] p-6 rounded-2xl border border-slate-700">
            <div>
                <h1 class="text-2xl font-black uppercase tracking-wider"><i class="fas fa-sync-alt text-emerald-400 mr-2"></i>ATUALIZADOR <span class="text-emerald-400">GITHUB</span></h1>
                <p class="text-xs text-slate-400 mt-1 font-mono">Repositório: <?= htmlspecialchars($repo) ?> (branch <?= htmlspecialchars($branch) ?>)</p>
            </div>
            <div class="flex gap-3">
                <a href="updater.php" class="bg-emerald-600 hover:bg-emerald-500 text-white px-4 py-2 rounded-lg font-bold text-sm flex items-center gap-1.5"><i class="fas fa-redo"></i> VERIFICAR AGORA</a>
                <a href="index.php" class="bg-slate-700 hover:bg-slate-600 text-white px-4 py-2 rounded-lg font-bold text-sm flex items-center gap-1.5"><i class="fas fa-arrow-left"></i> VOLTAR</a>
            </div>
        </div>

        <?php if ($successMsg): ?>
            <div class="bg-emerald-500/20 text-emerald-400 p-4 rounded-xl border border-emerald-500/50 font-bold"><?= htmlspecialchars($successMsg) ?></div>
        <?php endif; ?>
        <?php if ($errorMsg): ?>
            <div class="bg-rose-500/20 text-rose-400 p-4 rounded-xl border border-rose-500/50 font-bold"><?= htmlspecialchars($errorMsg) ?></div>
        <?php endif; ?>

        <!-- Version Comparison -->
        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
            <div class="bg-[#1e1e1e] border border-slate-700 p-5 rounded-2xl">
                <div class="text-xs font-bold uppercase tracking-widest text-slate-400 mb-2">Versão no Servidor (Local)</div>
                <div class="text-2xl font-black text-white">v<?= htmlspecialchars($localVersionData['version'] ?? '0.0.0') ?></div>
                <div class="text-xs font-mono text-slate-400 mt-1">Commit registrado: <?= $localSha ? htmlspecialchars(substr($localSha, 0, 7)) : 'Ainda não sincronizado' ?></div>
                <?php if (!empty($localVersionData['notes'])): ?>
                    <p class="text-xs text-slate-300 mt-3 bg-[#121213] p-3 rounded-lg border border-slate-800"><?= htmlspecialchars($localVersionData['notes']) ?></p>
                <?php endif; ?>
            </div>

            <div class="bg-[#1e1e1e] border border-slate-700 p-5 rounded-2xl">
                <div class="text-xs font-bold uppercase tracking-widest text-slate-400 mb-2">Última Versão no GitHub</div>
                <?php if ($remoteInfo): ?>
                    <div class="text-2xl font-black text-emerald-400">v<?= htmlspecialchars($remoteVersionData['version'] ?? ($localVersionData['version'] ?? '?')) ?></div>
                    <div class="text-xs font-mono text-slate-400 mt-1">Commit: <?= htmlspecialchars($remoteInfo['short_sha']) ?> &bull; <?= htmlspecialchars(substr($remoteInfo['date'], 0, 10)) ?></div>
                    <p class="text-xs text-slate-300 mt-3 bg-[#121213] p-3 rounded-lg border border-slate-800"><?= htmlspecialchars($remoteInfo['message']) ?></p>
                <?php else: ?>
                    <div class="text-rose-400 font-bold text-sm">Offline / Erro ao consultar GitHub</div>
                <?php endif; ?>
            </div>
        </div>

        <!-- Pending DB Migrations -->
        <div class="bg-[#1e1e1e] border border-slate-700 p-6 rounded-2xl">
            <h2 class="text-lg font-black uppercase tracking-wider mb-3 flex items-center gap-2">
                <i class="fas fa-database text-amber-400"></i> Atualizações de Banco de Dados (`sql/updates/`)
            </h2>
            <?php if (empty($pendingMigrations)): ?>
                <div class="text-sm text-emerald-400 font-bold"><i class="fas fa-check-circle mr-1"></i> Banco de dados está 100% atualizado!</div>
            <?php else: ?>
                <form method="POST" class="space-y-3">
                    <input type="hidden" name="action" value="run_migrations">
                    <div class="space-y-2">
                        <?php foreach ($pendingMigrations as $mig): ?>
                            <label class="flex items-center gap-3 bg-[#121213] p-3 rounded-xl border border-amber-500/40 cursor-pointer">
                                <input type="checkbox" name="migrations[]" value="<?= htmlspecialchars($mig) ?>" checked class="w-4 h-4 accent-amber-500">
                                <span class="font-mono text-sm text-amber-300"><?= htmlspecialchars($mig) ?></span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                    <button type="submit" class="bg-amber-600 hover:bg-amber-500 text-white font-bold px-5 py-3 rounded-xl text-sm uppercase tracking-wider">
                        <i class="fas fa-play mr-1.5"></i> Executar SQL Pendente
                    </button>
                </form>
            <?php endif; ?>
        </div>

        <!-- Files to Pull -->
        <div class="bg-[#1e1e1e] border border-slate-700 p-6 rounded-2xl">
            <h2 class="text-lg font-black uppercase tracking-wider mb-2 flex items-center gap-2">
                <i class="fas fa-cloud-download-alt text-indigo-400"></i> Arquivos para Atualizar
            </h2>
            <?php if ($remoteInfo && $localSha === $remoteInfo['sha']): ?>
                <div class="text-sm text-emerald-400 font-bold py-2"><i class="fas fa-check-circle mr-1"></i> O servidor já está na mesma versão do GitHub (<?= htmlspecialchars($remoteInfo['short_sha']) ?>).</div>
            <?php elseif (!empty($changedFiles)): ?>
                <p class="text-xs text-slate-400 mb-4">
                    <?= $compareMode === 'diff' ? 'Exibindo apenas os arquivos alterados entre o seu servidor e o GitHub.' : 'Primeira sincronização: selecione os arquivos do app para puxar e registrar o commit atual (arquivos sensíveis como api/db.php vêm desmarcados por segurança).' ?>
                </p>
                <form method="POST" class="space-y-4">
                    <input type="hidden" name="action" value="apply_files">
                    <input type="hidden" name="remote_sha" value="<?= htmlspecialchars($remoteInfo['sha'] ?? '') ?>">
                    <div class="max-h-96 overflow-y-auto space-y-1.5 pr-1">
                        <?php foreach ($changedFiles as $f): ?>
                            <label class="flex items-center justify-between bg-[#121213] px-3 py-2 rounded-lg border border-slate-800 hover:border-slate-600 cursor-pointer text-xs">
                                <div class="flex items-center gap-2.5 min-w-0">
                                    <input type="checkbox" name="files[]" value="<?= htmlspecialchars($f['path']) ?>" <?= $f['protected'] ? '' : 'checked' ?> class="w-4 h-4 accent-emerald-500">
                                    <span class="font-mono text-slate-200 truncate"><?= htmlspecialchars($f['path']) ?></span>
                                </div>
                                <span class="px-2 py-0.5 rounded text-[10px] font-bold uppercase shrink-0 <?= $f['protected'] ? 'bg-rose-500/20 text-rose-400' : 'bg-indigo-500/20 text-indigo-300' ?>">
                                    <?= $f['protected'] ? 'Protegido' : htmlspecialchars($f['status']) ?>
                                </span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                    <button type="submit" class="w-full bg-emerald-600 hover:bg-emerald-500 text-white font-black uppercase tracking-wider py-3.5 rounded-xl transition-colors">
                        <i class="fas fa-download mr-2"></i> Baixar e Aplicar Selecionados
                    </button>
                </form>
            <?php else: ?>
                <div class="text-sm text-slate-400">Nenhum arquivo pendente encontrado.</div>
            <?php endif; ?>
        </div>

        <?php if (!empty($logs)): ?>
            <div class="bg-[#121213] border border-slate-700 p-5 rounded-2xl font-mono text-xs space-y-1">
                <?php foreach ($logs as $l): ?>
                    <div><?= htmlspecialchars($l) ?></div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</body>
</html>
