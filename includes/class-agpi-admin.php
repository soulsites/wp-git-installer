<?php
if (!defined('ABSPATH')) {
    exit;
}

/** Verwaltungsseite, Formular und AJAX-Endpunkte. */
class AGPI_Admin {

    const PAGE_SLUG  = 'github-plugin-installer';
    const CAPABILITY = 'manage_options';
    const AJAX_NONCE = 'github_installer_nonce';
    const FORM_NONCE = 'github_installer_install';

    private $store;
    private $tokens;

    public function __construct(AGPI_Project_Store $store, AGPI_Token_Store $tokens) {
        $this->store  = $store;
        $this->tokens = $tokens;
    }

    public function register() {
        add_action('admin_menu', array($this, 'add_menu'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_assets'));

        $ajax_actions = array(
            'preview_github_repo'    => 'ajax_preview',
            'get_github_versions'    => 'ajax_versions',
            'check_plugin_status'    => 'ajax_status',
            'save_github_project'    => 'ajax_save',
            'update_github_project'  => 'ajax_update',
            'delete_github_project'  => 'ajax_delete',
            'get_github_project'     => 'ajax_get',
            'sync_github_project'    => 'ajax_sync',
            'check_github_installer' => 'ajax_check_self',
            'save_github_token'      => 'ajax_save_token',
            'delete_github_token'    => 'ajax_delete_token',
        );
        foreach ($ajax_actions as $action => $method) {
            add_action('wp_ajax_' . $action, function () use ($method) {
                $this->handle_ajax($method);
            });
        }
    }

    public function add_menu() {
        add_plugins_page('GitHub Plugin & Theme Installer', 'GitHub Installer', self::CAPABILITY, self::PAGE_SLUG, array($this, 'render_page'));
    }

    public function enqueue_assets($hook) {
        if ($hook !== 'plugins_page_' . self::PAGE_SLUG) {
            return;
        }
        // Dateizeit als Version, damit nach einer Selbstaktualisierung kein alter Browser-Cache greift.
        wp_enqueue_style('github-plugin-installer-admin', plugins_url('admin.css', AGPI_FILE), array(), filemtime(AGPI_DIR . '/admin.css'));
        wp_enqueue_script('github-plugin-installer', plugins_url('installer-script.js', AGPI_FILE), array('jquery'), filemtime(AGPI_DIR . '/installer-script.js'), true);
        wp_localize_script('github-plugin-installer', 'github_installer', array(
            'ajax_url' => admin_url('admin-ajax.php'),
            'nonce'    => wp_create_nonce(self::AJAX_NONCE),
        ));
    }

    /* ---------- Formular ---------- */

    private function handle_form() {
        check_admin_referer(self::FORM_NONCE, 'github_installer_form_nonce');

        $project = $this->project_from_request();

        try {
            $deployer = $this->create_deployer($project);
            $this->render_notice('success', $deployer->deploy());
        } catch (Exception $e) {
            $this->render_notice('error', $e->getMessage());
            return;
        }

        $project->name = sanitize_text_field($this->input('project_name'));
        if ($this->input_bool('save_as_project') && $project->name !== '') {
            $project->last_synced = current_time('mysql');
            $this->store->save($project);
            $this->render_notice('success', 'Projekt erfolgreich gespeichert!');
        }
    }

    private function render_notice($type, $message) {
        echo '<div class="notice notice-' . esc_attr($type) . '"><p>' . nl2br(esc_html($message)) . '</p></div>';
    }

    /* ---------- AJAX ---------- */

    /** Gemeinsame Prüfung und Fehlerbehandlung; die Methoden geben die Erfolgsdaten zurück. */
    private function handle_ajax($method) {
        check_ajax_referer(self::AJAX_NONCE, 'nonce');

        if (!current_user_can(self::CAPABILITY)) {
            wp_send_json_error('Insufficient permissions.');
        }

        try {
            $result = $this->$method();
        } catch (Throwable $e) {
            error_log('[WP-Git-Installer] ' . $method . ': ' . $e->getMessage());
            wp_send_json_error($e->getMessage());
        }
        wp_send_json_success($result);
    }

    private function ajax_sync() {
        $project  = $this->requested_project();
        $deployer = $this->create_deployer($project);

        try {
            $message = $deployer->deploy();
        } catch (Throwable $e) {
            error_log('[WP-Git-Installer] Sync ' . $project->id . ' (' . $project->repo_url . '): ' . $e->getMessage());
            wp_send_json_error(array(
                'message' => 'Synchronisierung fehlgeschlagen. ' . $e->getMessage(),
                'debug'   => $deployer->get_log(),
            ));
        }

        $project->last_synced = current_time('mysql');
        $this->store->save($project);

        return $message;
    }

    private function ajax_check_self() {
        $deployer  = $this->create_deployer($this->store->get_self());
        $installed = $deployer->get_installed_commit();
        $remote    = $deployer->get_remote_commit();

        if ($installed === $remote) {
            return array('up_to_date' => true, 'message' => 'Der Installer ist aktuell (' . substr($remote, 0, 7) . ').');
        }

        return array(
            'up_to_date' => false,
            'message'    => 'Anderer Stand verfügbar: ' . ($installed !== '' ? substr($installed, 0, 7) : 'unbekannt') . ' → ' . substr($remote, 0, 7),
        );
    }

    private function ajax_save() {
        $project       = $this->project_from_request();
        $project->name = sanitize_text_field($this->input('name'));
        $this->assert_saveable($project);
        $project->last_synced = current_time('mysql');
        $this->store->save($project);

        return array('message' => 'Projekt erfolgreich gespeichert!', 'project_id' => $project->id);
    }

    private function ajax_update() {
        $existing = $this->requested_project();
        $project  = $this->project_from_request();

        $project->id          = $existing->id;
        $project->name        = sanitize_text_field($this->input('name'));
        $project->last_synced = $existing->last_synced;

        if ($project->id === AGPI_Project_Store::SELF_ID) {
            $project->name       = $existing->name;
            $project->type       = $existing->type;
            $project->target_dir = $existing->target_dir;
        }
        if ($project->token_id === '' && $project->access_token === '') {
            $project->access_token = $existing->access_token;
        }

        $this->assert_saveable($project);
        $this->store->save($project);

        return array('message' => 'Projekt erfolgreich aktualisiert!', 'project' => $this->public_data($project));
    }

    private function ajax_delete() {
        if (!$this->store->delete($this->input('project_id'))) {
            throw new RuntimeException('Projekt konnte nicht gelöscht werden.');
        }

        return 'Projekt erfolgreich gelöscht!';
    }

    private function ajax_save_token() {
        $this->tokens->save($this->input('name'), $this->input('token'));

        return 'Token gespeichert.';
    }

    private function ajax_delete_token() {
        $token_id = $this->input('token_id');
        $used_by  = $this->projects_using_token($token_id);
        if ($used_by) {
            throw new RuntimeException('Der Token wird noch verwendet von: ' . implode(', ', $used_by));
        }
        $this->tokens->delete($token_id);

        return 'Token gelöscht.';
    }

    private function ajax_get() {
        return $this->public_data($this->requested_project());
    }

    private function ajax_status() {
        $project = $this->project_from_request();
        $project->validate();
        $target = $project->get_target_path();

        if (!file_exists($target)) {
            return array('status' => 'not_installed');
        }
        $deployer = new AGPI_Deployer($project);
        $commit   = $deployer->get_installed_commit();

        return array('status' => 'installed', 'version' => $commit !== '' ? substr($commit, 0, 7) : 'Unknown');
    }

    private function ajax_versions() {
        $tags = $this->github_api('/tags?per_page=100');
        if (empty($tags)) {
            throw new RuntimeException('No tags found in the repository.');
        }

        return wp_list_pluck($tags, 'name');
    }

    private function ajax_preview() {
        $content = '<ul>';
        foreach ($this->github_api('/contents') as $item) {
            $content .= '<li>' . esc_html($item['name']) . ' (' . esc_html($item['type']) . ')</li>';
        }

        return $content . '</ul>';
    }

    private function github_api($endpoint) {
        $project = $this->project_from_request();
        // Beim Bearbeiten ist das Token-Feld leer - dann den gespeicherten Token verwenden.
        if ($project->token_id === '' && $project->access_token === '' && $this->input('project_id') !== '') {
            $project->access_token = $this->requested_project()->access_token;
        }

        if (!preg_match('~^github\.com/([^/]+/[^/]+)$~', AGPI_Git::normalize_url($project->repo_url), $match)) {
            throw new InvalidArgumentException('Invalid GitHub URL provided.');
        }

        $headers = array('Accept' => 'application/vnd.github.v3+json', 'User-Agent' => 'WordPress/GitHub Plugin Installer');
        $token = $this->tokens->resolve($project);
        if ($token !== '') {
            $headers['Authorization'] = 'token ' . $token;
        }

        $response = wp_remote_get('https://api.github.com/repos/' . $match[1] . $endpoint, array('headers' => $headers));
        if (is_wp_error($response)) {
            throw new RuntimeException('GitHub-Anfrage fehlgeschlagen: ' . $response->get_error_message());
        }
        $data = json_decode(wp_remote_retrieve_body($response), true);
        if (wp_remote_retrieve_response_code($response) !== 200 || !is_array($data)) {
            throw new RuntimeException('GitHub-Anfrage fehlgeschlagen: ' . (isset($data['message']) ? $data['message'] : 'Unerwartete Antwort'));
        }

        return $data;
    }

    /* ---------- Eingaben ---------- */

    private function input($key) {
        return isset($_POST[$key]) && is_string($_POST[$key]) ? wp_unslash($_POST[$key]) : '';
    }

    private function input_bool($key) {
        return !in_array($this->input($key), array('', '0', 'false'), true);
    }

    private function project_from_request() {
        return new AGPI_Project(array(
            'type'              => $this->input('type'),
            'repo_url'          => $this->input('repo_url'),
            'source_path'       => $this->input('source_path'),
            'target_dir'        => $this->input('target_dir'),
            'is_private'        => $this->input_bool('is_private'),
            'access_token'      => $this->input('access_token'),
            'token_id'          => $this->input('token_id'),
            'version'           => $this->input('version'),
            'respect_gitignore' => $this->input_bool('respect_gitignore'),
        ));
    }

    private function requested_project() {
        $project = $this->store->get($this->input('project_id'));
        if (!$project) {
            throw new RuntimeException('Projekt nicht gefunden.');
        }

        return $project;
    }

    private function assert_saveable(AGPI_Project $project) {
        if ($project->name === '' || $project->repo_url === '') {
            throw new InvalidArgumentException('Name und Repository URL sind erforderlich.');
        }
        $project->validate();
        $this->tokens->resolve($project); // wirft, wenn der gewählte Token nicht existiert
    }

    private function create_deployer(AGPI_Project $project) {
        return new AGPI_Deployer($project, $this->tokens->resolve($project));
    }

    /** @return string[] Namen aller Projekte, die den gespeicherten Token nutzen. */
    private function projects_using_token($token_id) {
        $names = array();
        foreach (array_merge(array_values($this->store->all()), array($this->store->get_self())) as $project) {
            if ($project->token_id === $token_id) {
                $names[] = $project->name;
            }
        }

        return $names;
    }

    /** Projektdaten für den Browser - ohne Token. */
    private function public_data(AGPI_Project $project) {
        $data = $project->to_array();
        unset($data['access_token']);

        return $data;
    }

    /* ---------- Ausgabe ---------- */

    private function render_token_select($id) {
        ?>
        <label for="<?php echo esc_attr($id); ?>">Token auswählen</label>
        <select id="<?php echo esc_attr($id); ?>" name="token_id" class="regular-text">
            <?php foreach ($this->tokens->all() as $token): ?>
                <option value="<?php echo esc_attr($token['id']); ?>"><?php echo esc_html($token['name']); ?></option>
            <?php endforeach; ?>
            <option value="">Individuell eingeben</option>
        </select>
        <?php
    }

    private function render_token_card() {
        $tokens = $this->tokens->all();
        ?>
        <div class="github-card">
            <h2>Access Tokens</h2>
            <p class="description">Gespeicherte Tokens können bei jedem privaten Repository ausgewählt werden.</p>

            <?php if ($tokens): ?>
            <table class="wp-list-table widefat fixed striped projects-table">
                <thead>
                    <tr>
                        <th style="width: 30%;">Name</th>
                        <th style="width: 20%;">Token</th>
                        <th style="width: 35%;">Verwendet von</th>
                        <th style="width: 15%;">Aktionen</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($tokens as $token): ?>
                        <tr>
                            <td><strong><?php echo esc_html($token['name']); ?></strong></td>
                            <td>••••<?php echo esc_html(substr($token['token'], -4)); ?></td>
                            <td><?php echo esc_html(implode(', ', $this->projects_using_token($token['id'])) ?: '–'); ?></td>
                            <td class="project-actions">
                                <button type="button" class="button button-small github-delete-btn github-token-delete-btn" data-token-id="<?php echo esc_attr($token['id']); ?>" title="Token löschen">
                                    <span class="dashicons dashicons-trash"></span>
                                </button>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <?php endif; ?>

            <form id="github-token-form">
                <div class="form-section">
                    <label for="new_token_name">Name</label>
                    <input type="text" id="new_token_name" class="regular-text" required placeholder="z.B. Mein GitHub-Account">
                    <p class="description">Ein vorhandener Token mit gleichem Namen wird ersetzt – für alle Projekte, die ihn verwenden.</p>
                </div>
                <div class="form-section">
                    <label for="new_token_value">Token</label>
                    <input type="password" id="new_token_value" class="regular-text" required autocomplete="new-password">
                </div>
                <button type="submit" class="button button-primary">Token speichern</button>
            </form>
        </div>
        <?php
    }

    private function render_self_card() {
        $self     = $this->store->get_self();
        $deployer = new AGPI_Deployer($self);
        $commit   = $deployer->get_installed_commit();
        $plugin   = get_plugin_data(AGPI_FILE, false, false);
        ?>
        <div class="github-card">
            <h2>Installer aktualisieren</h2>
            <p class="description">
                Installiert: <strong>Version <?php echo esc_html($plugin['Version']); ?></strong><?php echo $commit !== '' ? ' (' . esc_html(substr($commit, 0, 7)) . ')' : ''; ?>
                · Quelle: <code><?php echo esc_html($self->repo_url); ?></code>
                · <?php echo esc_html($self->version !== '' ? $self->version : 'Standard-Branch'); ?>
            </p>
            <div class="project-actions">
                <button type="button" class="button github-check-self-btn">Auf Updates prüfen</button>
                <button type="button" class="button button-primary github-sync-btn" data-project-id="<?php echo esc_attr($self->id); ?>">
                    <span class="dashicons dashicons-update"></span> Installer aktualisieren
                </button>
                <button type="button" class="button github-edit-btn" data-project-id="<?php echo esc_attr($self->id); ?>" title="Quelle bearbeiten">
                    <span class="dashicons dashicons-edit"></span>
                </button>
            </div>
            <div class="github-sync-status" data-project-id="<?php echo esc_attr($self->id); ?>"></div>
        </div>
        <?php
    }

    public function render_page() {
        if (!current_user_can(self::CAPABILITY)) {
            return;
        }
        if (isset($_POST['install_update_plugin'])) {
            $this->handle_form();
        }

        $saved_projects = $this->store->all();
        ?>
        <div class="wrap github-installer-container">
            <h1><?php echo esc_html(get_admin_page_title()); ?></h1>

            <!-- Installation/Update Form -->
            <div class="github-card">
                <h2>Plugin oder Theme installieren / aktualisieren</h2>
                <form method="post" action="" id="github-project-form">
                    <?php wp_nonce_field(self::FORM_NONCE, 'github_installer_form_nonce'); ?>
                    <div class="form-section" id="type_section">
                        <label for="type">Typ</label>
                        <select id="type" name="type" class="regular-text">
                            <option value="plugin">Plugin</option>
                            <option value="theme">Theme</option>
                        </select>
                    </div>

                    <div class="form-section">
                        <label for="repo_url">GitHub Repository URL *</label>
                        <input type="text" id="repo_url" name="repo_url" class="regular-text" required placeholder="https://github.com/username/repository.git">
                        <p class="description">Die vollständige URL zu Ihrem GitHub Repository</p>
                    </div>

                    <div class="form-section" id="source_path_section">
                        <label for="source_path">Unterordner im Repository</label>
                        <input type="text" id="source_path" name="source_path" class="regular-text" placeholder="Standard: Wurzel des Repositories">
                        <p class="description">Nur nötig, wenn das Plugin/Theme nicht direkt in der Wurzel liegt, z.&nbsp;B. <code>plugins/mein-plugin</code>.</p>
                    </div>

                    <div class="form-section" id="target_dir_section">
                        <label for="target_dir">Zielordner</label>
                        <input type="text" id="target_dir" name="target_dir" class="regular-text">
                        <p class="description">Ordnername unter <code class="github-target-root">wp-content/plugins/</code>. Leer lassen für den Standard (Repository- bzw. Unterordnername).</p>
                    </div>

                    <div class="form-section">
                        <label class="checkbox-label">
                            <input type="checkbox" id="is_private" name="is_private">
                            <span>Privates Repository (benötigt Access Token)</span>
                        </label>
                    </div>

                    <div class="form-section" id="access_token_section" style="display: none;">
                        <?php $this->render_token_select('token_id'); ?>
                        <div id="access_token_custom">
                            <label for="access_token">GitHub Access Token</label>
                            <input type="password" id="access_token" name="access_token" class="regular-text" autocomplete="new-password">
                            <p class="description">
                                Token erstellen unter: <a href="https://github.com/settings/tokens" target="_blank">GitHub Settings → Personal access tokens</a>
                            </p>
                        </div>
                    </div>

                    <div class="form-section" id="version_section" style="display: none;">
                        <label for="version">Version / Tag auswählen</label>
                        <select id="version" name="version" class="regular-text">
                            <option value="">-- Bitte warten, lade Versionen... --</option>
                        </select>
                        <span class="loading-indicator" id="version-loading">Lade verfügbare Versionen...</span>
                    </div>

                    <div class="form-section">
                        <label class="checkbox-label">
                            <input type="checkbox" id="save_as_project" name="save_as_project">
                            <span>Als Projekt speichern (für spätere Updates)</span>
                        </label>
                        <p class="description">Wenn aktiviert, können Sie dieses Plugin/Theme später einfach über die Projektliste aktualisieren</p>
                    </div>

                    <div class="form-section" id="project_name_section" style="display: none;">
                        <label for="project_name">Projektname</label>
                        <input type="text" id="project_name" name="project_name" class="regular-text" placeholder="z.B. Mein Projekt">
                        <p class="description">Ein einprägsamer Name für dieses Projekt</p>
                    </div>

                    <div class="form-section">
                        <label class="checkbox-label">
                            <input type="checkbox" id="respect_gitignore" name="respect_gitignore">
                            <span>.gitignore beachten (vendor, node_modules etc. entfernen)</span>
                        </label>
                        <p class="description">Nach dem Download werden Verzeichnisse und Dateien entfernt, die in der <code>.gitignore</code> des Repositories aufgeführt sind. Spart Speicherplatz, wenn der Vendor-Ordner im Repository eingecheckt ist.</p>
                    </div>

                    <div class="button-group">
                        <?php submit_button('Installieren / Aktualisieren', 'primary large', 'install_update_plugin', false); ?>
                    </div>

                    <div id="plugin_status"></div>
                </form>
            </div>

            <!-- Saved Projects -->
            <?php if (!empty($saved_projects)): ?>
            <div class="github-card">
                <h2>Gespeicherte Projekte</h2>
                <p class="description">Diese Projekte können mit einem Klick aktualisiert werden</p>

                <table class="wp-list-table widefat fixed striped projects-table">
                    <thead>
                        <tr>
                            <th style="width: 12%;">Projektname</th>
                            <th style="width: 22%;">Repository / Ziel</th>
                            <th style="width: 7%;">Typ</th>
                            <th style="width: 11%;">Version</th>
                            <th style="width: 10%;">Zugriff</th>
                            <th style="width: 12%;">Letzte Aktualisierung</th>
                            <th style="width: 26%;">Aktionen</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($saved_projects as $project): ?>
                            <tr data-project-id="<?php echo esc_attr($project->id); ?>">
                                <td><strong><?php echo esc_html($project->name); ?></strong></td>
                                <td>
                                    <code><?php echo esc_html($project->repo_url); ?></code>
                                    <p class="github-project-path"><?php echo esc_html('/' . $project->source_path . ' → ' . ($project->is_theme() ? 'themes/' : 'plugins/') . $project->get_target_name()); ?></p>
                                </td>
                                <td><?php echo esc_html($project->get_type_label()); ?></td>
                                <td><?php echo esc_html($project->version !== '' ? $project->version : 'Standard-Branch'); ?></td>
                                <td>
                                    <span class="<?php echo $project->is_private ? 'dashicons dashicons-lock' : 'dashicons dashicons-unlock'; ?>" title="<?php echo $project->is_private ? 'Privat' : 'Öffentlich'; ?>"></span>
                                    <?php echo $project->is_private ? 'Privat' : 'Öffentlich'; ?>
                                </td>
                                <td><?php echo esc_html(date('d.m.Y H:i', strtotime($project->last_synced))); ?></td>
                                <td class="project-actions">
                                    <button class="button button-small github-edit-btn" data-project-id="<?php echo esc_attr($project->id); ?>" title="Projekt bearbeiten">
                                        <span class="dashicons dashicons-edit"></span>
                                    </button>
                                    <button class="button button-small button-primary github-sync-btn" data-project-id="<?php echo esc_attr($project->id); ?>" title="Projekt aktualisieren">
                                        <span class="dashicons dashicons-update"></span>
                                    </button>
                                    <button class="button button-small github-delete-btn" data-project-id="<?php echo esc_attr($project->id); ?>" title="Projekt löschen">
                                        <span class="dashicons dashicons-trash"></span>
                                    </button>
                                </td>
                            </tr>
                            <tr class="github-sync-status-row" data-project-id="<?php echo esc_attr($project->id); ?>" style="display: none;">
                                <td colspan="7">
                                    <div class="github-sync-status" data-project-id="<?php echo esc_attr($project->id); ?>"></div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php else: ?>
            <div class="github-card">
                <div class="info-box">
                    <p><strong>💡 Tipp:</strong> Aktivieren Sie "Als Projekt speichern" beim Installieren, um es hier zur einfachen Verwaltung zu speichern.</p>
                </div>
            </div>
            <?php endif; ?>

            <?php $this->render_token_card(); ?>

            <?php $this->render_self_card(); ?>

            <!-- Edit Project Modal -->
            <div id="edit-project-modal" class="github-modal" style="display: none;">
                <div class="github-modal-overlay"></div>
                <div class="github-modal-content">
                    <div class="github-modal-header">
                        <h2>Projekt bearbeiten</h2>
                        <button class="github-modal-close" title="Schließen">
                            <span class="dashicons dashicons-no-alt"></span>
                        </button>
                    </div>
                    <div class="github-modal-body">
                        <form id="edit-project-form">
                            <input type="hidden" id="edit_project_id" name="project_id">

                            <div class="form-section" id="edit_name_section">
                                <label for="edit_project_name">Projektname *</label>
                                <input type="text" id="edit_project_name" name="name" class="regular-text" required>
                            </div>

                            <div class="form-section" id="edit_type_section">
                                <label for="edit_type">Typ</label>
                                <select id="edit_type" name="type" class="regular-text">
                                    <option value="plugin">Plugin</option>
                                    <option value="theme">Theme</option>
                                </select>
                            </div>

                            <div class="form-section">
                                <label for="edit_repo_url">GitHub Repository URL *</label>
                                <input type="text" id="edit_repo_url" name="repo_url" class="regular-text" required>
                                <p class="description">Die vollständige URL zu Ihrem GitHub Repository</p>
                            </div>

                            <div class="form-section" id="edit_source_path_section">
                                <label for="edit_source_path">Unterordner im Repository</label>
                                <input type="text" id="edit_source_path" name="source_path" class="regular-text" placeholder="Standard: Wurzel des Repositories">
                                <p class="description">Nur nötig, wenn das Plugin/Theme nicht direkt in der Wurzel liegt, z.&nbsp;B. <code>plugins/mein-plugin</code>.</p>
                            </div>

                            <div class="form-section" id="edit_target_dir_section">
                                <label for="edit_target_dir">Zielordner</label>
                                <input type="text" id="edit_target_dir" name="target_dir" class="regular-text">
                                <p class="description">Ordnername unter <code class="github-target-root">wp-content/plugins/</code>. Leer lassen für den Standard (Repository- bzw. Unterordnername).</p>
                            </div>

                            <div class="form-section">
                                <label class="checkbox-label">
                                    <input type="checkbox" id="edit_is_private" name="is_private">
                                    <span>Privates Repository (benötigt Access Token)</span>
                                </label>
                            </div>

                            <div class="form-section" id="edit_access_token_section" style="display: none;">
                                <?php $this->render_token_select('edit_token_id'); ?>
                                <div id="edit_access_token_custom">
                                    <label for="edit_access_token">GitHub Access Token</label>
                                    <input type="password" id="edit_access_token" name="access_token" class="regular-text" autocomplete="new-password" placeholder="Leer lassen, um das bestehende Token zu behalten">
                                    <p class="description">
                                        Leer lassen, um das bestehende Token zu behalten. Token erstellen unter: <a href="https://github.com/settings/tokens" target="_blank">GitHub Settings → Personal access tokens</a>
                                    </p>
                                </div>
                            </div>

                            <div class="form-section" id="edit_version_section">
                                <label for="edit_version">Version / Tag auswählen</label>
                                <select id="edit_version" name="version" class="regular-text">
                                    <option value="">-- Bitte warten, lade Versionen... --</option>
                                </select>
                                <span class="loading-indicator" id="edit-version-loading">Lade verfügbare Versionen...</span>
                            </div>

                            <div class="form-section">
                                <label class="checkbox-label">
                                    <input type="checkbox" id="edit_respect_gitignore" name="respect_gitignore">
                                    <span>.gitignore beachten (vendor, node_modules etc. entfernen)</span>
                                </label>
                                <p class="description">Bei jedem Update werden Verzeichnisse und Dateien entfernt, die in der <code>.gitignore</code> des Repositories aufgeführt sind.</p>
                            </div>

                            <div class="github-modal-footer">
                                <button type="button" class="button github-modal-close">Abbrechen</button>
                                <button type="submit" class="button button-primary" id="save-project-btn">
                                    <span class="dashicons dashicons-yes"></span> Änderungen speichern
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>
        <?php
    }
}
