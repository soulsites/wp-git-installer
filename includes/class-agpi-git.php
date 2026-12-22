<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Dünne Hülle um die Git-Kommandozeile.
 *
 * Alle Methoden werfen bei Fehlern eine RuntimeException, deren Text bereits
 * von Zugangsdaten bereinigt ist und damit angezeigt/geloggt werden darf.
 *
 * Der Access-Token wird nur als URL an fetch/clone/ls-remote übergeben und nie
 * dauerhaft in die .git/config des Zielverzeichnisses geschrieben.
 */
class AGPI_Git {

    private $repo_url;
    private $access_token;

    /** @var string[] Protokoll der ausgeführten Schritte (für "Details anzeigen"). */
    private $steps = array();

    public function __construct($repo_url, $access_token = '') {
        $this->repo_url     = $repo_url;
        $this->access_token = $access_token;
    }

    public function get_steps() {
        return $this->steps;
    }

    /**
     * Prüft, ob $dir selbst die Wurzel eines Git-Repositories ist.
     *
     * Die Existenz von .git allein reicht nicht: Ist .git beschädigt, sucht Git
     * in den übergeordneten Verzeichnissen weiter und "checkout -f"/"clean"
     * würden dann z. B. ein Repository der gesamten WordPress-Installation treffen.
     */
    public function is_repository($dir) {
        if (!file_exists($dir . '/.git')) {
            return false;
        }

        return $this->try_run($this->in($dir, 'rev-parse --show-prefix'), $output)
            && trim(implode('', $output)) === '';
    }

    /** Zeigt "origin" in $dir auf dasselbe Repository wie dieses Objekt? */
    public function has_same_origin($dir) {
        return $this->try_run($this->in($dir, 'config --get remote.origin.url'), $output)
            && !empty($output)
            && self::normalize_url($output[0]) === self::normalize_url($this->repo_url);
    }

    /** Commit-Hash des ausgecheckten Stands oder '' wenn unbekannt. */
    public function get_head_commit($dir) {
        return $this->try_run($this->in($dir, 'rev-parse HEAD'), $output) && !empty($output) ? trim($output[0]) : '';
    }

    /** Holt alle Branches und Tags. */
    public function fetch($dir) {
        // Ohne Token "origin" verwenden, damit z. B. SSH-Remotes weiter funktionieren.
        $remote = $this->access_token !== '' ? $this->authenticated_url() : 'origin';

        $this->run(
            'git fetch',
            $this->in($dir, 'fetch --force --tags ' . escapeshellarg($remote) . ' ' . escapeshellarg('+refs/heads/*:refs/remotes/origin/*'))
        );
    }

    /**
     * Löst Version (Tag, Branch oder Commit) bzw. den Standard-Branch auf.
     *
     * @return array{commit: string, branch: string} branch ist nur beim Standard-Branch gesetzt.
     */
    public function resolve($dir, $version = '') {
        $branch     = '';
        $candidates = array('refs/tags/' . $version, 'refs/remotes/origin/' . $version, $version);

        if ($version === '') {
            $branch     = $this->get_default_branch($dir);
            $candidates = array('refs/remotes/origin/' . $branch);
        }

        foreach ($candidates as $candidate) {
            if ($this->try_run($this->in($dir, 'rev-parse --verify --quiet ' . escapeshellarg($candidate . '^{commit}')), $output)) {
                return array('commit' => trim($output[0]), 'branch' => $branch);
            }
        }

        throw new RuntimeException('Version bzw. Branch "' . ($version !== '' ? $version : $branch) . '" wurde im Repository nicht gefunden.');
    }

    /** Liest eine Datei aus einem Commit, ohne ihn auszuchecken (null = nicht vorhanden). */
    public function read_file($dir, $commit, $path) {
        return $this->try_run($this->in($dir, 'show ' . escapeshellarg($commit . ':' . $path)), $output)
            ? implode("\n", $output)
            : null;
    }

    /** Setzt $dir hart auf den aufgelösten Stand; lokale Änderungen gehen verloren. */
    public function checkout($dir, array $target) {
        $arguments = $target['branch'] !== ''
            ? '-B ' . escapeshellarg($target['branch']) . ' ' . escapeshellarg('refs/remotes/origin/' . $target['branch'])
            : '--detach ' . escapeshellarg($target['commit']);

        $this->run('git checkout', $this->in($dir, 'checkout -f ' . $arguments));
        $this->run('git clean', $this->in($dir, 'clean -fd'));
    }

    /**
     * Klont das Repository.
     *
     * @param bool $shallow Nur den gewünschten Stand ohne Historie laden.
     */
    public function clone_to($dir, $version = '', $shallow = false) {
        $options = '';
        if ($shallow) {
            $options = '--depth 1 ' . ($version !== '' ? '--branch ' . escapeshellarg($version) . ' ' : '');
        }

        $this->run('git clone', 'git clone ' . $options . escapeshellarg($this->authenticated_url()) . ' ' . escapeshellarg($dir));
        $this->run('git remote set-url', $this->in($dir, 'remote set-url origin ' . escapeshellarg($this->repo_url)));

        if (!$shallow && $version !== '') {
            $this->checkout($dir, $this->resolve($dir, $version));
        }
    }

    /** Commit-Hash der Version bzw. des Standard-Branches direkt vom Remote. */
    public function get_remote_commit($version = '') {
        $refs = $version === ''
            ? array('HEAD')
            : array('refs/tags/' . $version . '^{}', 'refs/tags/' . $version, 'refs/heads/' . $version);

        $output = $this->run(
            'git ls-remote',
            'git ls-remote ' . escapeshellarg($this->authenticated_url()) . ' ' . implode(' ', array_map('escapeshellarg', $refs))
        );

        $commits = array();
        foreach ($output as $line) {
            if (preg_match('/^([0-9a-f]{40,64})\s+(\S+)$/', $line, $match)) {
                $commits[$match[2]] = $match[1];
            }
        }
        foreach ($refs as $ref) {
            if (isset($commits[$ref])) {
                return $commits[$ref];
            }
        }

        throw new RuntimeException('Version "' . ($version !== '' ? $version : 'HEAD') . '" wurde im Repository nicht gefunden.');
    }

    /**
     * Der Standard-Branch wird direkt beim Remote erfragt: Der lokale Cache
     * refs/remotes/origin/HEAD wird nur beim Klonen gesetzt und veraltet, wenn
     * der Standard-Branch auf GitHub gewechselt wird.
     */
    private function get_default_branch($dir) {
        $remote = $this->access_token !== '' ? $this->authenticated_url() : 'origin';

        if ($this->try_run($this->in($dir, 'ls-remote --symref ' . escapeshellarg($remote) . ' HEAD'), $output)) {
            foreach ($output as $line) {
                if (preg_match('~^ref:\s*refs/heads/(\S+)\s+HEAD$~', $line, $match)) {
                    return $match[1];
                }
            }
        }

        return 'main';
    }

    private function in($dir, $command) {
        return 'git -C ' . escapeshellarg($dir) . ' ' . $command;
    }

    private function authenticated_url() {
        return $this->access_token !== ''
            ? preg_replace_callback('~^https://~i', function () {
                return 'https://' . $this->access_token . '@';
            }, $this->repo_url)
            : $this->repo_url;
    }

    /** Führt einen Schritt aus, protokolliert ihn und wirft bei Fehlern. */
    private function run($label, $command) {
        $ok     = $this->try_run($command, $output, $exit_code);
        $detail = $this->redact(trim(implode("\n", array_filter(array_map('trim', $output)))));

        $this->steps[] = $label . ' — Exit ' . $exit_code . ($detail !== '' ? ': ' . $detail : '');

        if (!$ok) {
            throw new RuntimeException($label . ' fehlgeschlagen (Exit-Code ' . $exit_code . "):\n" . ($detail !== '' ? $detail : 'Keine Ausgabe.'));
        }

        return $output;
    }

    /**
     * Die Subshell sorgt dafür, dass 2>&1 für den gesamten Befehl gilt; ohne
     * GIT_TERMINAL_PROMPT=0 könnte Git auf eine Passworteingabe warten.
     */
    private function try_run($command, &$output = null, &$exit_code = null) {
        $output    = array();
        $exit_code = 0;
        exec('( export GIT_TERMINAL_PROMPT=0; ' . $command . ' ) 2>&1', $output, $exit_code);

        return $exit_code === 0;
    }

    /** Entfernt den Token und jede "user:pass@host"-Form aus Git-Ausgaben. */
    private function redact($text) {
        if ($this->access_token !== '') {
            $text = str_replace($this->access_token, '***', $text);
        }

        return preg_replace('~(https?://)[^/\s:@]+(:[^/\s@]*)?@~i', '$1***@', $text);
    }

    /** "https://token@github.com/A/B.git" und "git@github.com:a/b" → "github.com/a/b" */
    public static function normalize_url($url) {
        $url = strtolower(trim($url));
        $url = preg_replace('~^[a-z+]+://~', '', $url, -1, $has_scheme);
        $url = preg_replace('~^[^/@]+@~', '', $url);
        if (!$has_scheme) {
            $url = preg_replace('~^([^/:]+):~', '$1/', $url);
        }

        return preg_replace('~\.git$~', '', rtrim($url, '/'));
    }
}
