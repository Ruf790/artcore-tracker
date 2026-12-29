<?php

declare(strict_types=1);

// Disallow direct access to this file for security reasons
if (!defined("IN_ARTCORE")) {
    die("Direct initialization of this file is not allowed.<br /><br />Please make sure IN_ARTCORE is defined.");
}

/**
 * Login handling class, provides common structure to handle login events.
 */
class LoginDataHandler extends DataHandler
{
    public $language_file = 'datahandler_login';
    public $language_prefix = 'logindata';

    public array $login_data = [];

    /**
     * Verify username exists
     */
    public function verify_username(): bool
    {
        $this->get_login_data();

        if (empty($this->login_data) || empty($this->login_data['id'])) {
            $this->invalid_combination(true);
            return false;
        }

        return true;
    }

    /**
     * Verify password matches
     */
    public function verify_password(bool $strict = true): bool
    {
        global $db, $artcore;

        $this->get_login_data();

        if (empty($this->login_data['username'])) {
            // Username must be validated to apply a password to
            $this->invalid_combination();
            return false;
        }

        $user = &$this->data;

        if (empty($this->login_data['id'])) {
            $this->invalid_combination();
        }

        if ($strict) {
            if (empty($this->login_data['loginkey'])) {
                $this->login_data['loginkey'] = generate_loginkey();

                $db->sql_query_prepared(
                    "UPDATE users SET loginkey = ? WHERE id = ?",
                    [$this->login_data['loginkey'], $this->login_data['id']]
                );
            }
        }

        if (!verify_user_password($this->login_data, $user['password'])) {
            $this->invalid_combination(true);
            return false;
        }

        return true;
    }

    /**
     * Handle invalid login combination
     */
    public function invalid_combination(bool $show_login_attempts = false): void
    {
        global $db, $lang, $artcore, $failedlogincount, $failedlogintext;

        $login_text = '';

        if ($show_login_attempts) {
            if ($failedlogincount != 0 && $failedlogintext == 1 && !empty($this->login_data['id'])) {
                $logins = login_attempt_check($this->login_data['id'], false) + 1;
                $login_text = sprintf(
                    $lang->datahandler_login['logindata_failed_login_again'] ?? '<br />Failed login attempts: %d',
                    $failedlogincount - $logins
                );
            }
        }

        $this->set_error('invalidpwordusername', $login_text);
    }

    /**
     * Get login data for user
     */
    public function get_login_data(): void
    {
        $user = &$this->data;

        $options = ['fields' => '*'];
        $this->login_data = get_user_by_username($user['username'] ?? '', $options) ?: [];
    }

    /**
     * Validate login credentials
     */
    public function validate_login(): bool
    {
        $user = &$this->data;

        // CAPTCHA verification completely removed from login process

        if (array_key_exists('username', $user)) {
            $this->verify_username();
        }

        if (array_key_exists('password', $user)) {
            $this->verify_password();
        }

        $this->set_validated(true);

        return count($this->get_errors()) === 0;
    }

    /**
     * Complete login process
     */
    public function complete_login(): bool
    {
        global $db, $artcore, $session;

        $user = &$this->login_data;

        // Login
        my_setcookie('loginattempts', "1");

        // Новая сессия для пользователя: старый sid (если был) удаляется,
        // выдаётся свежий random_bytes-sid и ставится cookie "sid".
        // Гостевых строк в sessions больше нет, поэтому UPDATE по старому sid не нужен.
        $session->regenerate_session((int)$user['id']);

        $db->sql_query_prepared(
            "UPDATE users SET loginattempts = ? WHERE id = ?",
            [1, $user['id']]
        );

        $remember = null;
        if (!isset($artcore->input['remember']) || $artcore->input['remember'] != "yes") {
            $remember = -1;
        }

        my_setcookie("artcoreuser", $user['id'] . "_" . $user['loginkey'], $remember, true, "lax");

        return true;
    }
}