<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Ein GitHub-Projekt: welches Repository (und welcher Unterordner darin)
 * wohin installiert wird.
 */
class AGPI_Project {

    const TYPE_PLUGIN = 'plugin';
    const TYPE_THEME  = 'theme';

    public $id;
    public $name;
    public $type;
    public $repo_url;
    /** Unterordner im Repository, '' = Wurzel. */
    public $source_path;
    /** Abweichender Zielordner, '' = Standard (siehe get_target_name()). */
    public $target_dir;
    public $is_private;
    /** Individuell eingegebener Token; leer, wenn $token_id gesetzt ist. */
    public $access_token;
    /** ID eines gespeicherten Tokens (AGPI_Token_Store), '' = individueller Token. */
    public $token_id;
    public $version;
    public $respect_gitignore;
    public $last_synced;

    /** Fehlende Schlüssel (Projekte aus Version < 2.2) erhalten das bisherige Verhalten. */
    public function __construct(array $data) {
        $data = array_merge(array(
            'id'                => '',
            'name'              => '',
            'type'              => self::TYPE_PLUGIN,
            'repo_url'          => '',
            'source_path'       => '',
            'target_dir'        => '',
            'is_private'        => false,
            'access_token'      => '',
            'token_id'          => '',
            'version'           => '',
            'respect_gitignore' => false,
            'last_synced'       => '',
        ), $data);

        $this->id                = (string) $data['id'];
        $this->name              = sanitize_text_field($data['name']);
        $this->type              = $data['type'] === self::TYPE_THEME ? self::TYPE_THEME : self::TYPE_PLUGIN;
        $this->repo_url          = esc_url_raw(trim($data['repo_url']));
        $this->source_path       = self::clean_path($data['source_path']);
        $this->target_dir        = self::clean_path($data['target_dir']);
        $this->is_private        = (bool) $data['is_private'];
        $this->token_id          = $this->is_private ? sanitize_title($data['token_id']) : '';
        $this->access_token      = $this->token_id === '' ? sanitize_text_field($data['access_token']) : '';
        $this->version           = sanitize_text_field($data['version']);
        $this->respect_gitignore = (bool) $data['respect_gitignore'];
        $this->last_synced       = (string) $data['last_synced'];
    }

    public function to_array() {
        return get_object_vars($this);
    }

    /** @throws InvalidArgumentException mit einer anzeigbaren Meldung. */
    public function validate() {
        if (!filter_var($this->repo_url, FILTER_VALIDATE_URL) || !preg_match('~^https?://[^/]+/.+~i', $this->repo_url)) {
            throw new InvalidArgumentException('Ungültige Repository-URL. Erwartet wird z. B. https://github.com/username/repository.git');
        }

        if ($this->source_path !== '') {
            foreach (explode('/', $this->source_path) as $segment) {
                if ($segment === '' || $segment === '.' || $segment === '..' || strtolower($segment) === '.git' || preg_match('/[\\\\\x00-\x1f]/', $segment)) {
                    throw new InvalidArgumentException('Ungültiger Unterordner im Repository: ' . $this->source_path);
                }
            }
        }

        // WordPress findet Plugins nur direkt unter plugins/, Themes auch eine Ebene tiefer.
        $segments = explode('/', $this->get_target_name());
        if (count($segments) > ($this->is_theme() ? 2 : 1)) {
            throw new InvalidArgumentException($this->is_theme()
                ? 'Der Zielordner für Themes darf höchstens zwei Ebenen tief sein (z. B. gruppe/mein-theme).'
                : 'Der Zielordner für Plugins muss ein einzelner Ordnername sein (z. B. mein-plugin).');
        }
        foreach ($segments as $segment) {
            if (!preg_match('/^[A-Za-z0-9_][A-Za-z0-9._ -]*$/', $segment)) {
                throw new InvalidArgumentException('Ungültiger Zielordner: ' . $this->get_target_name());
            }
        }

        if ($this->version !== '' && !preg_match('/^[^\s\-:~^][^\s:~^]*$/', $this->version)) {
            throw new InvalidArgumentException('Ungültige Version: ' . $this->version);
        }
    }

    public function is_theme() {
        return $this->type === self::TYPE_THEME;
    }

    public function get_type_label() {
        return $this->is_theme() ? 'Theme' : 'Plugin';
    }

    /** Zielordner relativ zu plugins/ bzw. themes/. */
    public function get_target_name() {
        if ($this->target_dir !== '') {
            return $this->target_dir;
        }
        if ($this->source_path !== '') {
            return basename($this->source_path);
        }

        return strtolower(basename((string) parse_url($this->repo_url, PHP_URL_PATH), '.git'));
    }

    public function get_root_dir() {
        return $this->is_theme() ? get_theme_root() : WP_PLUGIN_DIR;
    }

    public function get_target_path() {
        return $this->get_root_dir() . '/' . $this->get_target_name();
    }

    private static function clean_path($path) {
        return trim(preg_replace('~/+~', '/', trim((string) $path)), '/');
    }
}
