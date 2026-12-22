<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Speichert Projekte in den WordPress-Optionen.
 *
 * Der Installer selbst ist ein eingebautes Projekt mit der ID SELF_ID. Er liegt
 * in einer eigenen Option, ist immer vorhanden und kann nicht gelöscht werden.
 */
class AGPI_Project_Store {

    const OPTION      = 'github_installer_projects';
    const SELF_OPTION = 'github_installer_self';
    /** sanitize_title() entfernt "@", eine Kollision mit Projektnamen ist ausgeschlossen. */
    const SELF_ID     = '@self';
    const SELF_REPO   = 'https://github.com/soulsites/wp-git-installer.git';

    /** @return AGPI_Project[] */
    public function all() {
        return array_map(function ($data) {
            return new AGPI_Project($data);
        }, $this->read(self::OPTION));
    }

    /** @return AGPI_Project|null */
    public function get($id) {
        if ($id === self::SELF_ID) {
            return $this->get_self();
        }
        $projects = $this->read(self::OPTION);

        return isset($projects[$id]) ? new AGPI_Project($projects[$id]) : null;
    }

    public function get_self() {
        // Name, Typ und Zielordner sind fest: Der Installer aktualisiert immer
        // den Ordner, aus dem er gerade läuft - egal wie dieser heißt.
        return new AGPI_Project(array_merge(
            array('repo_url' => self::SELF_REPO),
            $this->read(self::SELF_OPTION),
            array(
                'id'         => self::SELF_ID,
                'name'       => 'GitHub Installer',
                'type'       => AGPI_Project::TYPE_PLUGIN,
                'target_dir' => dirname(plugin_basename(AGPI_FILE)),
            )
        ));
    }

    public function save(AGPI_Project $project) {
        if ($project->id === self::SELF_ID) {
            $data = $project->to_array();
            if ($data['repo_url'] === self::SELF_REPO) {
                unset($data['repo_url']); // Standard nicht einfrieren
            }
            update_option(self::SELF_OPTION, $data, false);
            return;
        }
        if ($project->id === '') {
            $project->id = sanitize_title($project->name);
        }
        $projects               = $this->read(self::OPTION);
        $projects[$project->id] = $project->to_array();
        update_option(self::OPTION, $projects);
    }

    public function delete($id) {
        $projects = $this->read(self::OPTION);
        if (!isset($projects[$id])) {
            return false;
        }
        unset($projects[$id]);
        update_option(self::OPTION, $projects);

        return true;
    }

    private function read($option) {
        $value = get_option($option, array());

        return is_array($value) ? $value : array();
    }
}
