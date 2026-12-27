<?php
/**
 * Authentication and user accounts
 */

require_once __DIR__ . '/../config/config.php';

class Auth {
    public function login($username, $password) {
        $user = dbRow(
            'SELECT u.*, r.name AS role_name, r.permissions FROM users u
             JOIN roles r ON u.role_id = r.id WHERE u.username = ? AND u.is_active = 1',
            [$username]
        );
        if (!$user || !password_verify((string)$password, $user['password_hash'])) {
            return false;
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        unset($_SESSION[CSRF_TOKEN_NAME]);
        $_SESSION['password_mark'] = passwordMark($user['password_hash']);
        $_SESSION['last_activity'] = time();
        storeUserInSession($user);
        logAudit('login', 'users', $user['id'], null, ['username' => $user['username']]);
        return true;
    }

    public function logout() {
        if (!empty($_SESSION['user_id'])) {
            logAudit('logout', 'users', $_SESSION['user_id']);
        }
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
    }

    /** Create a user. Callers must have checked the manage_users permission. */
    public function createUser(array $input) {
        $data = $this->validate($input);
        $password = $this->validPassword($input['password'] ?? '');
        $id = dbInsert('users', $data + ['password_hash' => password_hash($password, PASSWORD_DEFAULT)]);
        logAudit('create_user', 'users', $id, null, $data);
        return $id;
    }

    /** Update a user; a non-empty password also resets it. */
    public function updateUser($id, array $input) {
        $old = dbRow('SELECT * FROM users WHERE id = ?', [$id]);
        if (!$old) {
            throw new UserError('User not found.');
        }
        $data = $this->validate($input);
        if ((int)$id === currentUserId() && (!$data['is_active'] || $data['role_id'] !== (int)$old['role_id'])) {
            throw new UserError('You cannot deactivate your own account or change your own role.');
        }
        $changes = $data;
        if (($input['password'] ?? '') !== '') {
            $changes['password_hash'] = password_hash($this->validPassword($input['password']), PASSWORD_DEFAULT);
        }
        dbUpdate('users', $id, $changes);
        if (isset($changes['password_hash'])) {
            logAudit('reset_password', 'users', $id);
            $this->keepOwnSession($id, $changes['password_hash']);
        }
        logAudit('update_user', 'users', $id, $old, $data);
    }

    public function changePassword($id, $current, $new) {
        $hash = dbValue('SELECT password_hash FROM users WHERE id = ?', [$id]);
        if (!$hash || !password_verify((string)$current, $hash)) {
            throw new UserError('Your current password is not correct.');
        }
        $newHash = password_hash($this->validPassword($new), PASSWORD_DEFAULT);
        dbUpdate('users', $id, ['password_hash' => $newHash]);
        $this->keepOwnSession($id, $newHash);
        logAudit('change_password', 'users', $id);
    }

    private function keepOwnSession($id, $hash) {
        if ((int)$id === currentUserId()) {
            $_SESSION['password_mark'] = passwordMark($hash);
        }
    }

    private function validPassword($password) {
        if (!is_string($password) || strlen($password) < MIN_PASSWORD_LENGTH) {
            throw new UserError('Passwords must be at least ' . MIN_PASSWORD_LENGTH . ' characters.');
        }
        return $password;
    }

    private function validate(array $input) {
        $email = requiredText($input['email'] ?? '', 'Email', 100);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new UserError('Enter a valid email address.');
        }
        $roleId = (int)($input['role_id'] ?? 0);
        if (!dbValue('SELECT COUNT(*) FROM roles WHERE id = ?', [$roleId])) {
            throw new UserError('Choose a valid role.');
        }
        return [
            'username' => requiredText($input['username'] ?? '', 'Username', 50),
            'email' => $email,
            'first_name' => requiredText($input['first_name'] ?? '', 'First name', 50),
            'last_name' => requiredText($input['last_name'] ?? '', 'Last name', 50),
            'role_id' => $roleId,
            'is_active' => empty($input['is_active']) ? 0 : 1,
        ];
    }
}
