/**
 * Formularfelder eines Projekts. Wird für das Installationsformular (prefix '')
 * und den Bearbeiten-Dialog (prefix 'edit_') verwendet.
 */
class GithubProjectFields {
    constructor(prefix, loadingSelector) {
        this.prefix = prefix;
        this.loading = jQuery(loadingSelector);
        this.timer = null;
        this.requestId = 0;
        this.bindEvents();
        this.updateTarget();
        this.toggleCustomToken();
    }

    field(name) {
        return jQuery('#' + this.prefix + name);
    }

    bindEvents() {
        this.field('is_private').on('change', () => {
            this.togglePrivate(true);
            this.loadVersions();
        });
        this.field('token_id').on('change', () => {
            this.toggleCustomToken();
            this.loadVersions();
        });
        this.field('repo_url').add(this.field('access_token')).on('input', () => {
            clearTimeout(this.timer);
            this.timer = setTimeout(() => this.loadVersions(), 800);
        });
        this.field('type').on('change', () => this.updateTarget());
        this.field('repo_url').add(this.field('source_path')).on('input', () => this.updateTarget());
    }

    togglePrivate(animate) {
        var isPrivate = this.field('is_private').is(':checked');
        var section = this.field('access_token_section');

        if (animate) {
            section[isPrivate ? 'slideDown' : 'slideUp']();
        } else {
            section.toggle(isPrivate);
        }
        if (!isPrivate) {
            this.field('access_token').val('');
        }
    }

    /** Das Eingabefeld erscheint nur bei "Individuell eingeben". */
    toggleCustomToken() {
        this.field('access_token_custom').toggle(this.field('token_id').val() === '');
    }

    /** null = Vorauswahl: erster gespeicherter Token. */
    selectToken(tokenId) {
        var select = this.field('token_id');

        select.val(tokenId === null ? select.find('option').first().val() : tokenId);
        this.toggleCustomToken();
    }

    repoName() {
        return this.field('repo_url').val().trim().replace(/\/+$/, '').split('/').pop().replace(/\.git$/, '');
    }

    /** Zeigt den Standard-Zielordner als Platzhalter (Logik wie AGPI_Project::get_target_name). */
    updateTarget() {
        var isTheme = this.field('type').val() === 'theme';
        var sourcePath = this.field('source_path').val().trim().replace(/^\/+|\/+$/g, '');
        var name = sourcePath ? sourcePath.split('/').pop() : this.repoName().toLowerCase();

        this.field('target_dir').attr('placeholder', name ? 'Standard: ' + name : 'Standard: Name des Repositories');
        this.field('target_dir_section').find('.github-target-root').text(isTheme ? 'wp-content/themes/' : 'wp-content/plugins/');
    }

    values() {
        return {
            type: this.field('type').val(),
            repo_url: this.field('repo_url').val(),
            source_path: this.field('source_path').val(),
            target_dir: this.field('target_dir').val(),
            is_private: this.field('is_private').is(':checked'),
            token_id: this.field('token_id').val(),
            access_token: this.field('access_token').val(),
            version: this.field('version').val(),
            respect_gitignore: this.field('respect_gitignore').is(':checked')
        };
    }

    /** Wird vom Bearbeiten-Dialog überschrieben (Server nutzt dann den gespeicherten Token). */
    projectId() {
        return '';
    }

    setVersionOptions(emptyLabel, versions, selected) {
        var select = this.field('version').empty();

        select.append(jQuery('<option></option>').val('').text(emptyLabel));
        // Die gespeicherte Version immer anbieten, sonst ginge sie beim Speichern verloren.
        if (selected && versions.indexOf(selected) === -1) {
            versions = [selected].concat(versions);
        }
        versions.forEach(version => select.append(jQuery('<option></option>').val(version).text(version)));
        select.val(selected || '');
    }

    loadVersions(selected) {
        var requestId = ++this.requestId;
        var values = this.values();

        selected = selected === undefined ? values.version : selected;
        this.setVersionOptions('-- Bitte warten, lade Versionen... --', [], selected);

        if (!values.repo_url || values.repo_url.length < 10) {
            return;
        }

        this.field('version_section').slideDown();
        this.loading.show();

        GithubInstallerApi.post('get_github_versions', {
            project_id: this.projectId(),
            repo_url: values.repo_url,
            is_private: values.is_private,
            token_id: values.token_id,
            access_token: values.access_token
        }).then(
            versions => ['-- Neuester Stand (Standard-Branch) --', versions],
            error => {
                console.error('[WP-Git-Installer] Versionen:', error.message);
                return ['Keine Versionen/Tags gefunden (Standard-Branch)', []];
            }
        ).then(result => {
            // Antwort einer überholten Anfrage verwerfen
            if (requestId === this.requestId) {
                this.loading.hide();
                this.setVersionOptions(result[0], result[1], this.field('version').val());
            }
        });
    }
}

class GithubInstallerApi {
    /** Liefert die Antwortdaten oder schlägt mit {message, debug} fehl. */
    static post(action, data) {
        return new Promise((resolve, reject) => {
            jQuery.ajax({
                url: github_installer.ajax_url,
                type: 'POST',
                data: Object.assign({ action: action, nonce: github_installer.nonce }, data),
                success: response => {
                    if (response && response.success) {
                        resolve(response.data);
                        return;
                    }
                    var error = response ? response.data : null;
                    reject(error && typeof error === 'object' ? error : { message: error || 'Unbekannter Fehler' });
                },
                error: (xhr, textStatus, errorThrown) => {
                    reject({ message: 'Verbindungsfehler: HTTP ' + xhr.status + ' ' + (errorThrown || textStatus) });
                }
            });
        });
    }
}

class GithubEditModal {
    constructor() {
        this.modal = jQuery('#edit-project-modal');
        this.form = jQuery('#edit-project-form');
        this.saveButton = jQuery('#save-project-btn');
        this.fields = new GithubProjectFields('edit_', '#edit-version-loading');
        this.fields.projectId = () => jQuery('#edit_project_id').val();
        this.bindEvents();
    }

    bindEvents() {
        jQuery(document).on('click', '.github-edit-btn', event => this.open(jQuery(event.currentTarget).data('project-id')));
        jQuery(document).on('click', '.github-modal-close, .github-modal-overlay', () => this.close());
        this.form.on('submit', event => {
            event.preventDefault();
            this.save();
        });
    }

    open(projectId) {
        GithubInstallerApi.post('get_github_project', { project_id: projectId }).then(project => {
            var isSelf = project.id === '@self';

            jQuery('#edit_project_id').val(project.id);
            jQuery('#edit_project_name').val(project.name);
            ['type', 'repo_url', 'source_path', 'target_dir'].forEach(name => this.fields.field(name).val(project[name]));
            this.fields.field('is_private').prop('checked', !!project.is_private);
            this.fields.field('access_token').val('');
            this.fields.field('respect_gitignore').prop('checked', !!project.respect_gitignore);

            // Name, Typ und Zielordner des Installers selbst sind fest vorgegeben
            jQuery('#edit_name_section, #edit_type_section, #edit_target_dir_section').toggle(!isSelf);

            this.fields.selectToken(project.is_private ? project.token_id : null);
            this.fields.togglePrivate(false);
            this.fields.updateTarget();
            this.fields.loadVersions(project.version);
            this.modal.fadeIn(300);
        }).catch(error => alert('Fehler beim Laden des Projekts: ' + error.message));
    }

    close() {
        this.modal.fadeOut(300);
        this.form[0].reset();
        this.setSaving(false);
    }

    save() {
        this.setSaving(true);
        GithubInstallerApi.post('update_github_project', Object.assign(this.fields.values(), {
            project_id: jQuery('#edit_project_id').val(),
            name: jQuery('#edit_project_name').val()
        })).then(() => location.reload()).catch(error => {
            alert('Fehler beim Speichern: ' + error.message);
            this.setSaving(false);
        });
    }

    setSaving(isSaving) {
        this.saveButton.prop('disabled', isSaving).html(isSaving
            ? '<span class="dashicons dashicons-update"></span> Speichert...'
            : '<span class="dashicons dashicons-yes"></span> Änderungen speichern');
    }
}

class GithubTokenManager {
    constructor() {
        jQuery('#github-token-form').on('submit', event => {
            event.preventDefault();
            this.save();
        });
        jQuery(document).on('click', '.github-token-delete-btn', event => this.remove(jQuery(event.currentTarget).data('token-id')));
    }

    save() {
        this.send('save_github_token', { name: jQuery('#new_token_name').val(), token: jQuery('#new_token_value').val() });
    }

    remove(tokenId) {
        if (confirm('Möchten Sie diesen Token wirklich löschen?')) {
            this.send('delete_github_token', { token_id: tokenId });
        }
    }

    send(action, data) {
        GithubInstallerApi.post(action, data).then(() => location.reload()).catch(error => alert('Fehler: ' + error.message));
    }
}

class GithubInstallerPage {
    constructor() {
        this.fields = new GithubProjectFields('', '#version-loading');
        this.editModal = new GithubEditModal();
        this.tokenManager = new GithubTokenManager();
        this.bindEvents();
    }

    bindEvents() {
        jQuery('#save_as_project').on('change', event => this.toggleProjectName(event.currentTarget.checked));
        jQuery('#github-project-form').on('submit', () => this.validateForm());
        jQuery(document).on('click', '.github-sync-btn', event => this.sync(jQuery(event.currentTarget)));
        jQuery(document).on('click', '.github-delete-btn[data-project-id]', event => this.remove(jQuery(event.currentTarget)));
        jQuery(document).on('click', '.github-check-self-btn', event => this.checkSelf(jQuery(event.currentTarget)));
    }

    toggleProjectName(isVisible) {
        var nameField = jQuery('#project_name');
        var repoName = this.fields.repoName();

        jQuery('#project_name_section')[isVisible ? 'slideDown' : 'slideUp']();
        if (isVisible && !nameField.val() && repoName) {
            nameField.val(repoName.charAt(0).toUpperCase() + repoName.slice(1));
        }
    }

    validateForm() {
        if (jQuery('#save_as_project').is(':checked') && !jQuery('#project_name').val()) {
            alert('Bitte geben Sie einen Projektnamen ein oder deaktivieren Sie "Als Projekt speichern".');
            jQuery('#project_name').trigger('focus');
            return false;
        }
        if (!jQuery('#version').val()) {
            return confirm('Sie haben keine Version ausgewählt. Es wird die neueste Version vom Hauptbranch verwendet. Fortfahren?');
        }
        return true;
    }

    showStatus(projectId, state, message, debug) {
        var byId = '[data-project-id="' + projectId + '"]';
        var status = jQuery('.github-sync-status' + byId);

        jQuery('.github-sync-status-row' + byId).show();
        status.removeClass('success error loading').addClass(state).text(message).show();
        if (debug) {
            jQuery('<details></details>').append(jQuery('<summary></summary>').text('Details anzeigen'), document.createTextNode(debug)).appendTo(status);
        }
    }

    sync(button) {
        var projectId = button.data('project-id');

        button.prop('disabled', true);
        this.showStatus(projectId, 'loading', 'Synchronisierung läuft...');

        GithubInstallerApi.post('sync_github_project', { project_id: projectId }).then(message => {
            this.showStatus(projectId, 'success', '✓ ' + message);
            setTimeout(() => location.reload(), 2500);
        }).catch(error => {
            button.prop('disabled', false);
            console.error('[WP-Git-Installer] Sync-Fehler:', error.message, error.debug || '');
            this.showStatus(projectId, 'error', '✗ ' + error.message, error.debug);
        });
    }

    checkSelf(button) {
        button.prop('disabled', true);
        this.showStatus('@self', 'loading', 'Prüfe auf Updates...');

        GithubInstallerApi.post('check_github_installer', {})
            .then(result => this.showStatus('@self', result.up_to_date ? 'success' : 'loading', result.message))
            .catch(error => this.showStatus('@self', 'error', '✗ ' + error.message))
            .then(() => button.prop('disabled', false));
    }

    remove(button) {
        var projectId = button.data('project-id');

        if (!confirm('Möchten Sie dieses Projekt wirklich löschen?\n\nDas Plugin/Theme selbst wird nicht deinstalliert, nur die Projektverwaltung wird entfernt.')) {
            return;
        }

        button.prop('disabled', true);
        GithubInstallerApi.post('delete_github_project', { project_id: projectId }).then(() => location.reload()).catch(error => {
            alert('Fehler beim Löschen: ' + error.message);
            button.prop('disabled', false);
        });
    }
}

jQuery(function() {
    new GithubInstallerPage();
});
