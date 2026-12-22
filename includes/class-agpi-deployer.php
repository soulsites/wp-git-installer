<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Bringt den Stand eines Projekts in das Plugin- bzw. Theme-Verzeichnis.
 *
 * - Liegt am Ziel bereits das passende Git-Repository, wird es an Ort und
 *   Stelle aktualisiert (fetch + checkout).
 * - Sonst (Neuinstallation, Unterordner, ZIP-Installation) wird in ein
 *   temporäres Nachbarverzeichnis geklont, geprüft und erst dann getauscht.
 *   Schlägt etwas fehl, bleibt die laufende Version unverändert.
 */
class AGPI_Deployer {

    /** Herkunftsnachweis für Unterordner-Installationen, die kein .git enthalten. */
    const MARKER = '.agpi-source.json';

    private $project;
    private $git;
    private $backup_dir = '';

    public function __construct(AGPI_Project $project, $access_token = '') {
        $this->project = $project;
        $this->git     = new AGPI_Git($project->repo_url, $access_token);
    }

    /** Protokoll der Git-Schritte. */
    public function get_log() {
        return implode("\n", $this->git->get_steps());
    }

    /**
     * Installiert oder aktualisiert das Projekt.
     *
     * @return string Erfolgsmeldung (Klartext).
     */
    public function deploy() {
        $this->project->validate();

        if (function_exists('set_time_limit')) {
            @set_time_limit(300);
        }

        $target    = $this->project->get_target_path();
        $is_update = file_exists($target);

        if ($this->can_update_in_place($target)) {
            $this->update_in_place($target);
        } else {
            $this->replace_from_clone($target);
        }

        $this->flush_caches($target);

        return $this->project->get_type_label() . ' erfolgreich ' . ($is_update ? 'aktualisiert' : 'installiert') . '.'
            . ($this->backup_dir !== '' ? ' Der bisherige Ordner wurde gesichert als "' . basename($this->backup_dir) . '".' : '');
    }

    /** Installierter Commit oder '' wenn unbekannt (z. B. ZIP-Installation). */
    public function get_installed_commit() {
        $target = $this->project->get_target_path();

        if ($this->git->is_repository($target)) {
            return $this->git->get_head_commit($target);
        }
        $marker = $this->read_marker($target);

        return isset($marker['commit']) ? $marker['commit'] : '';
    }

    public function get_remote_commit() {
        $this->project->validate();

        return $this->git->get_remote_commit($this->project->version);
    }

    private function can_update_in_place($target) {
        return $this->project->source_path === ''
            && $this->git->is_repository($target)
            && $this->git->has_same_origin($target);
    }

    private function update_in_place($target) {
        $this->git->fetch($target);
        $resolved = $this->git->resolve($target, $this->project->version);

        // Vor dem Checkout prüfen, solange die laufende Version noch unberührt ist.
        if ($this->project->is_theme() && !$this->has_header((string) $this->git->read_file($target, $resolved['commit'], 'style.css'))) {
            throw new RuntimeException('Der gewählte Stand enthält kein gültiges Theme (style.css mit "Theme Name" fehlt).');
        }
        if ($this->is_own_directory($target) && $this->git->read_file($target, $resolved['commit'], basename(AGPI_FILE)) === null) {
            throw new RuntimeException($this->own_file_missing_message());
        }

        $this->git->checkout($target, $resolved);

        if ($this->project->respect_gitignore) {
            $this->remove_ignored($target, array($target . '/.gitignore'));
            $this->git_clean_ignored($target);
        }
    }

    private function replace_from_clone($target) {
        $has_source_path = $this->project->source_path !== '';
        // Führender Punkt: WordPress ignoriert den Ordner beim Suchen nach Plugins/Themes.
        $staging = $this->project->get_root_dir() . '/.agpi-staging-' . strtolower(wp_generate_password(16, false));

        try {
            $this->git->clone_to($staging, $this->project->version, $has_source_path);
            $source = $has_source_path ? $this->locate_source($staging) : $staging;
            $this->assert_package($source, $staging, $target);

            if ($this->project->respect_gitignore) {
                $this->remove_ignored($source, array_unique(array($staging . '/.gitignore', $source . '/.gitignore')));
            }
            if ($has_source_path) {
                file_put_contents($source . '/' . self::MARKER, wp_json_encode(array(
                    'repo'   => AGPI_Git::normalize_url($this->project->repo_url),
                    'path'   => $this->project->source_path,
                    'commit' => $this->git->get_head_commit($staging),
                )));
            }

            $this->swap($source, $target);
        } finally {
            $this->remove_dir($staging);
        }
    }

    /** Liefert den Unterordner im Klon; Symlinks aus dem Repository heraus sind nicht erlaubt. */
    private function locate_source($staging) {
        $root   = realpath($staging);
        $source = realpath($staging . '/' . $this->project->source_path);

        if ($source === false || !is_dir($source) || strpos($source, $root . '/') !== 0) {
            throw new RuntimeException('Der Unterordner "' . $this->project->source_path . '" existiert nicht im Repository.' . $this->suggest_paths($staging));
        }

        return $source;
    }

    private function assert_package($source, $staging, $target) {
        if ($this->is_own_directory($target) && !is_file($source . '/' . basename(AGPI_FILE))) {
            throw new RuntimeException($this->own_file_missing_message());
        }
        if (!$this->is_package($source)) {
            throw new RuntimeException(
                'Kein gültiges ' . $this->project->get_type_label() . ' gefunden in "/' . $this->project->source_path . '" ('
                . ($this->project->is_theme() ? 'style.css mit "Theme Name"' : 'PHP-Datei mit "Plugin Name"') . ' fehlt).'
                . $this->suggest_paths($staging)
            );
        }
    }

    private function is_package($dir) {
        $files = $this->project->is_theme() ? array($dir . '/style.css') : (glob($dir . '/*.php') ?: array());

        foreach ($files as $file) {
            // WordPress liest Header ebenfalls nur aus den ersten 8 KB.
            if (is_file($file) && $this->has_header((string) file_get_contents($file, false, null, 0, 8192))) {
                return true;
            }
        }

        return false;
    }

    private function has_header($content) {
        return (bool) preg_match('/^(?:[ \t]*<\?php)?[ \t\/*#@]*' . ($this->project->is_theme() ? 'Theme' : 'Plugin') . ' Name:/mi', $content);
    }

    /** Hinweis auf passende Unterordner (bis drei Ebenen tief). */
    private function suggest_paths($staging) {
        $found = array();
        foreach (array('/*', '/*/*', '/*/*/*') as $pattern) {
            foreach (glob($staging . $pattern, GLOB_ONLYDIR) ?: array() as $dir) {
                if (count($found) < 10 && $this->is_package($dir)) {
                    $found[] = substr($dir, strlen($staging) + 1);
                }
            }
        }

        return $found ? ' Mögliche Unterordner: ' . implode(', ', $found) : '';
    }

    /** Tauscht $target gegen $source; bei Fehlern wird der alte Stand wiederhergestellt. */
    private function swap($source, $target) {
        $old = '';

        if (!wp_mkdir_p(dirname($target))) {
            throw new RuntimeException('Ordner konnte nicht angelegt werden: ' . dirname($target));
        }
        if (file_exists($target)) {
            $marker     = $this->read_marker($target);
            $is_managed = isset($marker['repo'], $marker['path'])
                && $marker['repo'] === AGPI_Git::normalize_url($this->project->repo_url)
                && $marker['path'] === $this->project->source_path;

            $old = $target . '-backup-' . time();
            if (!@rename($target, $old)) {
                throw new RuntimeException('Vorhandener Ordner konnte nicht verschoben werden: ' . $target);
            }
            if (!$is_managed) {
                $this->backup_dir = $old;
            }
        }

        if (!@rename($source, $target)) {
            if ($old !== '') {
                rename($old, $target);
            }
            throw new RuntimeException('Neuer Stand konnte nicht nach ' . $target . ' verschoben werden.');
        }

        // Nur Ordner löschen, die nachweislich von diesem Projekt stammen.
        if ($old !== '' && $this->backup_dir === '') {
            $this->remove_dir($old);
        }
    }

    private function read_marker($dir) {
        $file = $dir . '/' . self::MARKER;
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

        return is_array($data) ? $data : array();
    }

    private function is_own_directory($target) {
        return realpath($target) === realpath(AGPI_DIR);
    }

    private function own_file_missing_message() {
        return 'Abgebrochen: Der gewählte Stand enthält die Installer-Datei "' . basename(AGPI_FILE) . '" nicht. Der Installer hätte sich damit selbst deaktiviert.';
    }

    private function git_clean_ignored($dir) {
        exec('git -C ' . escapeshellarg($dir) . ' clean -fdX 2>&1');
    }

    /** Entfernt eingecheckte Pfade, die in den .gitignore-Dateien ausdrücklich genannt sind. */
    private function remove_ignored($dir, array $gitignore_files) {
        $dir = realpath($dir);

        foreach (array_filter($gitignore_files, 'is_file') as $file) {
            foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                $path = rtrim(trim($line), '/');
                // Kommentare, Negationen, absolute Pfade, Platzhalter und ".." überspringen
                if ($path === '' || preg_match('~^[#!/]|[*?\[]|\.\.~', $path) || $path === '.' || $path === '.git') {
                    continue;
                }
                $full_path   = $dir . '/' . $path;
                $real_parent = realpath(dirname($full_path));
                if (!$real_parent || strpos($real_parent . '/', $dir . '/') !== 0) {
                    continue;
                }
                if (is_dir($full_path) && !is_link($full_path)) {
                    $this->remove_dir($full_path);
                } elseif (is_file($full_path) || is_link($full_path)) {
                    unlink($full_path);
                }
            }
        }
    }

    private function remove_dir($dir) {
        exec('rm -rf ' . escapeshellarg($dir) . ' 2>&1');
    }

    private function flush_caches($target) {
        if ($this->project->is_theme()) {
            wp_clean_themes_cache();
        } else {
            wp_clean_plugins_cache();
        }
        $this->invalidate_opcache($target);
    }

    /** Sonst führt PHP je nach OPcache-Einstellung weiter die alten Dateien aus. */
    private function invalidate_opcache($dir) {
        // Seit WP 5.5. wp_opcache_invalidate_directory() scheidet aus: braucht ein initialisiertes WP_Filesystem.
        if (!function_exists('wp_opcache_invalidate')) {
            return;
        }
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY,
            RecursiveIteratorIterator::CATCH_GET_CHILD
        );
        foreach ($files as $file) {
            if (strtolower($file->getExtension()) === 'php') {
                wp_opcache_invalidate($file->getPathname(), true);
            }
        }
    }
}
