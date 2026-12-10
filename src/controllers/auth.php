<?php
// Sign in and sign out through Amazon Cognito (Hosted UI).
// These routes exist only when AUTH_ENABLED=true.

// GET /login
// Registration, password reset and Google sign-in all happen on the Cognito page.
function auth_login_form(): void
{
    require_guest();

    if (!cognito_is_configured()) {
        abort(500, 'Sign-in is not configured. Set the COGNITO_* variables in .env.');
    }

    // After an explicit logout, make Cognito show the login form again instead
    // of silently reusing its own session (used when no logout URL is registered).
    $forceLogin = !empty($_SESSION['force_login']);
    unset($_SESSION['force_login']);

    redirect(cognito_authorize_url($forceLogin));
}

// GET /register
function auth_register_form(): void
{
    require_guest();
    redirect('/login');
}

// GET /login/callback
// Cognito sends the browser here with a one-time code after a successful sign-in.
function auth_callback(): void
{
    require_guest();

    $state = $_GET['state'] ?? null;
    $code = $_GET['code'] ?? null;
    $pending = $_SESSION['cognito_oauth'] ?? [];
    $oauth = is_string($state) && isset($pending[$state]) && is_array($pending[$state])
        ? $pending[$state]
        : null;

    if (config_bool('APP_DEBUG')) {
        error_log(sprintf(
            'Cognito callback: sid=%s cookie=%s incoming_state=%s pending=%s',
            session_id(),
            isset($_COOKIE['timecapsule_session']) ? 'yes' : 'no',
            is_string($state) ? $state : '-',
            is_array($pending) && $pending !== [] ? implode(',', array_keys($pending)) : 'none'
        ));
    }

    if (!is_array($oauth) || !is_string($state) || !hash_equals((string) ($oauth['state'] ?? ''), $state)) {
        error_log('Cognito callback rejected: state mismatch or missing session data.');
        // Do not redirect back to /login: with an active Cognito session that
        // creates an endless redirect loop and hides the error.
        abort(400, 'Your sign-in session expired. Please start the sign-in again.');
    }

    if (isset($_GET['error']) || !is_string($code) || $code === '') {
        $error = is_string($_GET['error'] ?? null) ? $_GET['error'] : 'missing_code';
        $description = is_string($_GET['error_description'] ?? null) ? $_GET['error_description'] : '';
        error_log('Cognito callback error: ' . $error . ' ' . $description);
        unset($_SESSION['cognito_oauth']);
        abort(400, 'Cognito did not complete the sign-in: ' . $error . ($description !== '' ? ' — ' . $description : ''));
    }

    try {
        $claims = cognito_exchange_code($code, $state);
        $user = cognito_sync_user($claims);
        login_user((int) $user['id']);
    } catch (Throwable $e) {
        error_log('Cognito sign-in failed: ' . $e->getMessage());
        unset($_SESSION['cognito_oauth']);
        // Show the reason instead of redirecting into a loop. The technical
        // message is visible only with APP_DEBUG=true.
        abort(500, 'Could not sign you in. Please try again.', config_bool('APP_DEBUG') ? $e->getMessage() : null);
    }

    flash('success', 'Welcome! You are signed in.');
    redirect('/');
}

// POST /logout
function auth_logout(): void
{
    require_user();

    $cognitoLogoutUrl = cognito_logout_url();
    logout_user();

    if ($cognitoLogoutUrl !== null) {
        // Full sign-out: also ends the Cognito session (the URL must be listed
        // under "Allowed sign-out URLs" in the app client).
        redirect($cognitoLogoutUrl);
    }

    // No Cognito logout URL configured: log out locally and ask Cognito to show
    // the login form on the next visit.
    $_SESSION['force_login'] = true;
    redirect('/login');
}
