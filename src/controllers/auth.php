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

    $oauth = $_SESSION['cognito_oauth'] ?? null;
    $state = $_GET['state'] ?? null;
    $code = $_GET['code'] ?? null;

    if (!is_array($oauth) || !is_string($state) || !hash_equals((string) ($oauth['state'] ?? ''), $state)) {
        unset($_SESSION['cognito_oauth']);
        flash('error', 'Your sign-in session expired. Please try again.');
        redirect('/login');
    }

    if (isset($_GET['error']) || !is_string($code) || $code === '') {
        unset($_SESSION['cognito_oauth']);
        flash('error', 'Sign-in was not completed. Please try again.');
        redirect('/login');
    }

    try {
        $claims = cognito_exchange_code($code);
        $user = cognito_sync_user($claims);
        login_user((int) $user['id']);
    } catch (Throwable $e) {
        error_log('Cognito sign-in failed: ' . $e->getMessage());
        unset($_SESSION['cognito_oauth']);

        // The two configuration mistakes that are easy to make in Cognito.
        $message = 'Could not sign you in. Please try again.';
        if (str_contains($e->getMessage(), 'invalid_client_secret')) {
            $message = 'Sign-in is misconfigured: set COGNITO_CLIENT_SECRET to the app client secret.';
        } elseif (str_contains($e->getMessage(), 'invalid_scope')) {
            $message = 'Sign-in is misconfigured: enable the openid and email scopes for the app client.';
        }
        flash('error', $message);
        redirect('/login');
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
