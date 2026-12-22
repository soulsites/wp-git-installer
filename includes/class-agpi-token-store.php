<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Benannte Access-Tokens, die mehrere Projekte gemeinsam nutzen können.
 *
 * Projekte speichern nur die ID: Wird ein Token ersetzt, gilt der neue Wert
 * sofort für alle Projekte.
 */
class AGPI_Token_Store {

    const OPTION = 'github_installer_tokens';

    /** @return array<string, array{id: string, name: string, token: string}> */
    public function all() {
        $tokens = get_option(self::OPTION, array());

        return is_array($tokens) ? $tokens : array();
    }

    /** Legt einen Token an; ein vorhandener mit gleichem Namen wird ersetzt. */
    public function save($name, $token) {
        $name  = sanitize_text_field($name);
        $token = sanitize_text_field($token);
        $id    = sanitize_title($name);

        if ($id === '' || $token === '') {
            throw new InvalidArgumentException('Name und Token sind erforderlich.');
        }

        $tokens      = $this->all();
        $tokens[$id] = array('id' => $id, 'name' => $name, 'token' => $token);
        update_option(self::OPTION, $tokens, false);
    }

    public function delete($id) {
        $tokens = $this->all();
        if (!isset($tokens[$id])) {
            throw new RuntimeException('Token nicht gefunden.');
        }
        unset($tokens[$id]);
        update_option(self::OPTION, $tokens, false);
    }

    /** Der für das Projekt gültige Token; '' bei öffentlichen Repositories. */
    public function resolve(AGPI_Project $project) {
        if (!$project->is_private) {
            return '';
        }
        if ($project->token_id === '') {
            return $project->access_token;
        }
        $tokens = $this->all();
        if (!isset($tokens[$project->token_id])) {
            throw new RuntimeException('Der ausgewählte gespeicherte Token existiert nicht mehr. Bitte das Projekt bearbeiten.');
        }

        return $tokens[$project->token_id]['token'];
    }
}
