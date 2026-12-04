#!/usr/bin/env php
<?php
/**
 * NEXUS Arcade – Selbsttest für die Workflow-Prüfung
 * ============================================================================
 * Prüft ohne Netzwerk und ohne installiertes actionlint:
 *
 *   1. die konservative YAML-Vorprüfung gegen gültige und kaputte Fixtures
 *   2. die Syntax des Pre-Push-Hooks
 *   3. simulierte Pre-Push-Läufe in temporären Git-Repositories: geprüft wird
 *      der Commit aus den Refs, nicht der absichtlich abweichende Arbeitsbaum
 *
 * Ist ACTIONLINT gesetzt, laufen die Hook-Szenarien zusätzlich mit actionlint.
 * Der Lint-Workflow übergibt dafür das dort heruntergeladene Binary.
 *
 * Aufruf:
 *   php scripts/check-workflows-selftest.php
 * Exit-Code 0 = alle Prüfungen bestanden.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Nur auf der Kommandozeile.\n");
}

$root    = dirname(__DIR__);
$checker = $root . '/scripts/check-workflows.php';
$hook    = $root . '/.githooks/pre-push';
$tmp     = sys_get_temp_dir() . '/nexus-workflow-selftest-' . bin2hex(random_bytes(6));
$zeros   = str_repeat('0', 40);

register_shutdown_function(static function () use ($tmp): void {
    remove_tree($tmp);
});

if (!is_file($checker) || !is_file($hook)) {
    fwrite(STDERR, "✗ checker oder Hook nicht gefunden.\n");
    exit(2);
}
if (!mkdir($tmp, 0777, true) && !is_dir($tmp)) {
    fwrite(STDERR, "✗ Temp-Verzeichnis konnte nicht angelegt werden: {$tmp}\n");
    exit(2);
}

$failures = 0;
$checks   = 0;

$actionlint = getenv('ACTIONLINT');
$actionlint = is_string($actionlint) && $actionlint !== '' && is_file($actionlint) ? $actionlint : null;

// ---------------------------------------------------------------- Fixtures
section('Konservative YAML-Vorprüfung');

$fixtures = $tmp . '/fixtures';
$goodDir  = $fixtures . '/good';
$badColon = $fixtures . '/bad-colon';
$badTab   = $fixtures . '/bad-tab';
$emptyDir = $fixtures . '/empty';

write_file_at($goodDir . '/good.yml', good_workflow());
write_file_at($badColon . '/bad-colon.yml', bad_colon_workflow());
write_file_at($badTab . '/bad-tab.yml', bad_tab_workflow());
if (!is_dir($emptyDir)) {
    @mkdir($emptyDir, 0777, true);
}

$result = run_checker($checker, $goodDir);
check($result['code'] === 0, 'gültige Workflows bestehen die Vorprüfung', format_result($result));
check(
    str_contains($result['stdout'], 'Keine offensichtlichen YAML-Fehler'),
    'gültige Workflows melden keinen Fehler'
);

$result = run_checker($checker, $badColon);
check($result['code'] === 1, 'unquotierter Doppelpunkt wird abgelehnt', format_result($result));
check(
    str_contains($result['stderr'], 'bad-colon.yml:1')
        && str_contains($result['stderr'], 'unquotierter Doppelpunkt'),
    'Meldung nennt Datei, Zeile und Ursache'
);

$result = run_checker($checker, $badTab);
check($result['code'] === 1, 'Tabulator in der Einrückung wird abgelehnt', format_result($result));
check(
    str_contains($result['stderr'], 'Tabulator in der Einrückung'),
    'Meldung nennt den Tabulator'
);

$result = run_checker($checker, $emptyDir);
check($result['code'] === 2, 'leeres Verzeichnis ist ein Bedienfehler', format_result($result));
check(
    str_contains($result['stderr'], 'Keine Workflow-Dateien'),
    'leeres Verzeichnis wird klar gemeldet'
);

$result = run([PHP_BINARY, $checker, '--gibt-es-nicht'], null, env_without(['ACTIONLINT']));
check($result['code'] === 2, 'unbekannte Option ist ein Bedienfehler', format_result($result));
check(
    str_contains($result['stderr'], 'Unbekannte Option'),
    'unbekannte Option wird klar gemeldet'
);

// ---------------------------------------------------------------- Hook
section('Pre-Push-Hook');

$shell = find_shell();
check($shell !== null, 'POSIX-Shell für den Hook gefunden');

if ($shell !== null) {
    $result = run([$shell, '-n', '.githooks/pre-push'], $root);
    check($result['code'] === 0, 'Hook ist syntaktisch gültig', format_result($result));

    $goodRepo = $tmp . '/repo-good';
    $goodReady = init_repo($goodRepo, $checker, $hook);
    check($goodReady, 'Test-Repository für gültige Workflows angelegt');

    if ($goodReady) {
        write_file_at($goodRepo . '/.github/workflows/good.yml', good_workflow());
        $goodSha = commit_all($goodRepo, 'Gültige Workflows');
        check($goodSha !== '', 'gültiger Commit angelegt');

        // Der Arbeitsbaum wird absichtlich kaputt gemacht. Geprüft werden muss
        // trotzdem die Workflow-Datei aus dem Commit.
        write_file_at($goodRepo . '/.github/workflows/good.yml', bad_colon_workflow());

        $goodRefs = "refs/heads/main {$goodSha} refs/heads/main {$zeros}\n";
        $result   = run_hook($shell, $goodRepo, $goodRefs, fallback_env());
        check(
            $result['code'] === 0,
            'Hook akzeptiert den guten Commit trotz kaputtem Arbeitsbaum',
            format_result($result)
        );
        check(
            str_contains($result['stdout'] . $result['stderr'], 'Prüfe Workflows aus Commit'),
            'Hook prüft den Commit aus den Pre-Push-Refs'
        );

        $result = run_hook(
            $shell,
            $goodRepo,
            "refs/heads/main {$zeros} refs/heads/main {$zeros}\n",
            fallback_env()
        );
        check($result['code'] === 0, 'Lösch-Push wird nicht geprüft', format_result($result));
    }

    $badRepo  = $tmp . '/repo-bad';
    $badReady = init_repo($badRepo, $checker, $hook);
    check($badReady, 'Test-Repository für kaputte Workflows angelegt');

    if ($badReady) {
        write_file_at($badRepo . '/.github/workflows/bad.yml', bad_colon_workflow());
        $badSha = commit_all($badRepo, 'Kaputte Workflows');
        check($badSha !== '', 'kaputter Commit angelegt');

        // Der Arbeitsbaum wird repariert, der Commit bleibt kaputt.
        write_file_at($badRepo . '/.github/workflows/bad.yml', good_workflow());

        $badRefs = "refs/heads/main {$badSha} refs/heads/main {$zeros}\n";
        $result  = run_hook($shell, $badRepo, $badRefs, fallback_env());
        check(
            $result['code'] === 1,
            'Hook lehnt den kaputten Commit trotz repariertem Arbeitsbaum ab',
            format_result($result)
        );
        check(
            str_contains($result['stderr'], 'unquotierter Doppelpunkt'),
            'Hook meldet den unquotierten Doppelpunkt'
        );
    }

    $plainRepo  = $tmp . '/repo-plain';
    $plainReady = init_repo($plainRepo, $checker, $hook);
    check($plainReady, 'Test-Repository ohne Workflows angelegt');

    if ($plainReady) {
        write_file_at($plainRepo . '/README.md', "# Test\n");
        $plainSha = commit_all($plainRepo, 'Ohne Workflows');
        check($plainSha !== '', 'Commit ohne Workflows angelegt');

        $result = run_hook(
            $shell,
            $plainRepo,
            "refs/heads/main {$plainSha} refs/heads/main {$zeros}\n",
            fallback_env()
        );
        check($result['code'] === 0, 'Push ohne Workflow-Verzeichnis läuft durch', format_result($result));
        check(
            !str_contains($result['stdout'], 'Prüfe Workflows'),
            'Commits ohne Workflow-Verzeichnis werden übersprungen'
        );
    }

    if ($actionlint !== null && $goodReady && isset($goodSha, $goodRefs)) {
        section('Hook mit actionlint');
        $result = run_hook($shell, $goodRepo, $goodRefs, actionlint_env($actionlint));
        check(
            $result['code'] === 0,
            'actionlint akzeptiert den guten Commit',
            format_result($result)
        );
    }

    if ($actionlint !== null && $badReady && isset($badSha, $badRefs)) {
        $result = run_hook($shell, $badRepo, $badRefs, actionlint_env($actionlint));
        check(
            $result['code'] !== 0,
            'actionlint lehnt den kaputten Commit ab',
            format_result($result)
        );
    }
}

echo "\n";
if ($failures > 0) {
    fwrite(STDERR, "✗ {$failures} von {$checks} Prüfungen fehlgeschlagen.\n");
    exit(1);
}

echo "✓ Alle {$checks} Prüfungen bestanden.\n";
exit(0);

// ---------------------------------------------------------------- Fixtures
function good_workflow(): string
{
    return <<<'YAML'
name: "Gute Prüfung: mit Doppelpunkt"

on:
  workflow_dispatch:

jobs:
  test:
    name: "Job: mit Doppelpunkt"
    runs-on: ubuntu-latest
    steps:
      - name: "Schritt: gequotet"
        run: |
          echo "name: unproblematisch"

      - name: Block mit Indikator
        run: |2-
          echo "ok"

      - name: >-
          Mehrzeilig: gefaltet
        run: echo ok
YAML;
}

function bad_colon_workflow(): string
{
    return <<<'YAML'
name: Frischimport: Shop-Schema prüfen

on:
  workflow_dispatch:

jobs:
  test:
    runs-on: ubuntu-latest
    steps:
      - run: echo ok
YAML;
}

function bad_tab_workflow(): string
{
    return "name: Tabulator\n\non:\n  workflow_dispatch:\n\njobs:\n  test:\n\truns-on: ubuntu-latest\n    steps:\n      - run: echo ok\n";
}

// ---------------------------------------------------------------- Helfer
function section(string $title): void
{
    echo "\n{$title}\n";
}

function check(bool $ok, string $label, string $detail = ''): void
{
    global $failures, $checks;
    $checks++;
    if ($ok) {
        echo "  ✓ {$label}\n";
        return;
    }
    $failures++;
    echo "  ✗ {$label}" . ($detail !== '' ? " – {$detail}" : '') . "\n";
}

/**
 * @param list<string> $command
 * @param array<string, string>|null $env
 * @return array{code:int, stdout:string, stderr:string}
 */
function run(array $command, ?string $cwd = null, ?array $env = null, string $stdin = ''): array
{
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];

    $process = @proc_open($command, $descriptors, $pipes, $cwd, $env);
    if (!is_resource($process)) {
        return ['code' => 127, 'stdout' => '', 'stderr' => 'proc_open fehlgeschlagen'];
    }

    if ($stdin !== '') {
        fwrite($pipes[0], $stdin);
    }
    fclose($pipes[0]);

    $stdout = (string) stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return ['code' => proc_close($process), 'stdout' => $stdout, 'stderr' => $stderr];
}

/**
 * @param array{code:int, stdout:string, stderr:string} $result
 */
function format_result(array $result): string
{
    $text = trim((string) preg_replace('/\s+/', ' ', $result['stdout'] . ' ' . $result['stderr']));
    if ($text === '') {
        return 'keine Ausgabe';
    }

    return strlen($text) > 240 ? substr($text, 0, 240) . ' …' : $text;
}

/**
 * @return array{code:int, stdout:string, stderr:string}
 */
function run_checker(string $checker, string $dir): array
{
    return run(
        [PHP_BINARY, $checker, '--dir=' . $dir, '--fallback'],
        null,
        env_without(['ACTIONLINT'])
    );
}

/**
 * @return array{code:int, stdout:string, stderr:string}
 */
function run_hook(string $shell, string $repo, string $refs, array $env): array
{
    return run([$shell, '.githooks/pre-push'], $repo, $env, $refs);
}

function find_shell(): ?string
{
    foreach (['sh', 'bash'] as $candidate) {
        if (run([$candidate, '-c', 'exit 0'])['code'] === 0) {
            return $candidate;
        }
    }

    return null;
}

function init_repo(string $repo, string $checker, string $hook): bool
{
    foreach ([$repo . '/scripts', $repo . '/.githooks', $repo . '/.github/workflows'] as $dir) {
        if (!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) {
            return false;
        }
    }

    if (!@copy($checker, $repo . '/scripts/check-workflows.php')) {
        return false;
    }
    if (!@copy($hook, $repo . '/.githooks/pre-push')) {
        return false;
    }

    return run(['git', 'init', '-q'], $repo)['code'] === 0
        && run(['git', 'config', 'user.name', 'NEXUS Selftest'], $repo)['code'] === 0
        && run(['git', 'config', 'user.email', 'selftest@example.invalid'], $repo)['code'] === 0;
}

function commit_all(string $repo, string $message): string
{
    run(['git', 'add', '-A'], $repo);
    $result = run(
        ['git', '-c', 'core.hooksPath=', '-c', 'commit.gpgsign=false', 'commit', '-q', '-m', $message],
        $repo
    );
    if ($result['code'] !== 0) {
        return '';
    }

    $result = run(['git', 'rev-parse', 'HEAD'], $repo);

    return $result['code'] === 0 ? trim($result['stdout']) : '';
}

function write_file_at(string $path, string $content): void
{
    $dir = dirname($path);
    if (!is_dir($dir)) {
        @mkdir($dir, 0777, true);
    }
    @file_put_contents($path, $content);
}

/**
 * Umgebung ohne störende ACTIONLINT-/Fallback-Schalter.
 *
 * @param list<string> $remove
 * @param array<string, string> $extra
 * @return array<string, string>
 */
function env_without(array $remove, array $extra = []): array
{
    $env = getenv();
    if (!is_array($env)) {
        $env = [];
    }

    foreach (array_keys($env) as $key) {
        foreach ($remove as $drop) {
            if (strcasecmp((string) $key, $drop) === 0) {
                unset($env[$key]);
            }
        }
    }

    foreach ($extra as $key => $value) {
        $env[$key] = $value;
    }

    return $env;
}

/**
 * @return array<string, string>
 */
function fallback_env(): array
{
    return env_without(
        ['ACTIONLINT'],
        ['CHECK_WORKFLOWS_FORCE_FALLBACK' => '1', 'CHECK_WORKFLOWS_NO_DOWNLOAD' => '1']
    );
}

/**
 * @return array<string, string>
 */
function actionlint_env(string $binary): array
{
    return env_without(
        ['CHECK_WORKFLOWS_FORCE_FALLBACK', 'CHECK_WORKFLOWS_NO_DOWNLOAD'],
        ['ACTIONLINT' => $binary]
    );
}

function remove_tree(string $path): void
{
    if (!file_exists($path)) {
        return;
    }

    if (!is_dir($path) || is_link($path)) {
        @chmod($path, 0666);
        @unlink($path);
        return;
    }

    foreach (scandir($path) ?: [] as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        remove_tree($path . '/' . $item);
    }
    @rmdir($path);
}
