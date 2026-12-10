<?php
// Amazon Cognito sign-in, using the Hosted UI and the OAuth 2.0
// "Authorization Code" flow with PKCE.
//
//   GET /login            -> redirect to Cognito's /oauth2/authorize
//   Cognito Hosted UI     -> the user signs up or logs in (email/password or Google)
//   GET /login/callback   -> Cognito sends a one-time code; we exchange it for tokens,
//                            verify the ID token, and store only the local user id.
//
// Passwords and tokens never touch our database, and the access/refresh tokens are
// not kept in the session: the app only needs to know who the user is.

function cognito_base64url_encode(string $bytes): string
{
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

function cognito_base64url_decode(string $text): string
{
    $text = strtr($text, '-_', '+/');
    $remainder = strlen($text) % 4;
    if ($remainder > 0) {
        $text .= str_repeat('=', 4 - $remainder);
    }

    $decoded = base64_decode($text, true);
    if ($decoded === false) {
        throw new RuntimeException('Invalid base64url data.');
    }
    return $decoded;
}

// ---------- configuration ----------

function cognito_region(): string
{
    return (string) config('COGNITO_REGION', config('AWS_REGION', 'eu-central-1'));
}

function cognito_user_pool_id(): string
{
    return (string) config('COGNITO_USER_POOL_ID');
}

function cognito_client_id(): string
{
    return (string) config('COGNITO_CLIENT_ID');
}

// Only confidential app clients have a secret. It stays on the server and is
// sent to the token endpoint with client_secret_post authentication.
function cognito_client_secret(): ?string
{
    $secret = config('COGNITO_CLIENT_SECRET');
    return $secret === null || $secret === '' ? null : $secret;
}

function cognito_domain(): string
{
    $domain = trim((string) config('COGNITO_DOMAIN'));
    if ($domain === '') {
        return '';
    }
    if (!preg_match('#^https?://#i', $domain)) {
        $domain = 'https://' . $domain;
    }
    return rtrim($domain, '/');
}

function cognito_scopes(): string
{
    // The app only needs the verified email. Add "profile" here only after it is
    // enabled for the app client in Cognito, otherwise Cognito returns invalid_scope.
    return (string) config('COGNITO_SCOPES', 'openid email');
}

// The exact URL registered in the app client's "Allowed callback URLs".
// COGNITO_REDIRECT_URI wins; otherwise APP_URL + /login/callback is used.
function cognito_redirect_uri(): string
{
    $explicit = config('COGNITO_REDIRECT_URI');
    if ($explicit !== null) {
        return $explicit;
    }
    return rtrim((string) config('APP_URL', 'http://localhost:8080'), '/') . '/login/callback';
}

function cognito_issuer(): string
{
    return sprintf('https://cognito-idp.%s.amazonaws.com/%s', cognito_region(), cognito_user_pool_id());
}

function cognito_is_configured(): bool
{
    return cognito_user_pool_id() !== ''
        && cognito_client_id() !== ''
        && cognito_domain() !== ''
        && cognito_redirect_uri() !== '';
}

// Sign-out URL, only when COGNITO_LOGOUT_URI is configured and registered under
// "Allowed sign-out URLs" in the app client. Otherwise the app performs a local
// logout and asks Cognito to show the login form again (prompt=login).
function cognito_logout_url(): ?string
{
    $logoutUri = config('COGNITO_LOGOUT_URI');
    if ($logoutUri === null || $logoutUri === '' || cognito_domain() === '') {
        return null;
    }
    return cognito_domain() . '/logout?' . http_build_query([
        'client_id' => cognito_client_id(),
        'logout_uri' => $logoutUri,
    ], '', '&', PHP_QUERY_RFC3986);
}

// ---------- step 1: send the browser to Cognito ----------

function cognito_authorize_url(bool $forceLogin = false): string
{
    if (!cognito_is_configured()) {
        abort(500, 'Sign-in is not configured. Set COGNITO_USER_POOL_ID, COGNITO_CLIENT_ID and COGNITO_DOMAIN.');
    }

    // state protects the callback from forged requests; the PKCE verifier and the
    // nonce are checked again when the code comes back.
    $state = cognito_base64url_encode(random_bytes(32));
    $verifier = cognito_base64url_encode(random_bytes(64));
    $nonce = cognito_base64url_encode(random_bytes(32));

    // Keep every pending attempt, keyed by state. If /login runs twice (two tabs,
    // a browser retry, or a redirect loop), an older callback can still find its
    // own verifier instead of failing with a state mismatch.
    if (!isset($_SESSION['cognito_oauth']) || !is_array($_SESSION['cognito_oauth'])) {
        $_SESSION['cognito_oauth'] = [];
    }
    // Sessions created by the previous version stored one entry directly.
    if (isset($_SESSION['cognito_oauth']['state'])) {
        $_SESSION['cognito_oauth'] = [];
    }
    foreach ($_SESSION['cognito_oauth'] as $key => $entry) {
        if (!is_array($entry) || time() - (int) ($entry['created_at'] ?? 0) > 600) {
            unset($_SESSION['cognito_oauth'][$key]);
        }
    }
    $_SESSION['cognito_oauth'][$state] = [
        'state' => $state,
        'verifier' => $verifier,
        'nonce' => $nonce,
        'created_at' => time(),
    ];

    if (config_bool('APP_DEBUG')) {
        error_log('Cognito authorize: sid=' . session_id() . ' state=' . $state);
    }

    $params = [
        'client_id' => cognito_client_id(),
        'response_type' => 'code',
        'scope' => cognito_scopes(),
        'redirect_uri' => cognito_redirect_uri(),
        'state' => $state,
        'nonce' => $nonce,
        'code_challenge' => cognito_base64url_encode(hash('sha256', $verifier, true)),
        'code_challenge_method' => 'S256',
    ];
    if ($forceLogin) {
        $params['prompt'] = 'login';
    }

    return cognito_domain() . '/oauth2/authorize?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
}

// ---------- step 2: exchange the code and verify the ID token ----------

function cognito_exchange_code(string $code, string $state): array
{
    $oauth = $_SESSION['cognito_oauth'][$state] ?? null;
    unset($_SESSION['cognito_oauth'][$state]);

    if (!is_array($oauth) || !isset($oauth['verifier'], $oauth['nonce'], $oauth['created_at'])) {
        throw new RuntimeException('The sign-in request has no PKCE verifier in the session.');
    }
    if (time() - (int) $oauth['created_at'] > 600) {
        throw new RuntimeException('The sign-in request is older than 10 minutes.');
    }

    $form = [
        'grant_type' => 'authorization_code',
        'client_id' => cognito_client_id(),
        'code' => $code,
        'redirect_uri' => cognito_redirect_uri(),
        'code_verifier' => $oauth['verifier'],
    ];
    if (cognito_client_secret() !== null) {
        $form['client_secret'] = cognito_client_secret();
    }

    [$status, $body] = cognito_http_request(cognito_domain() . '/oauth2/token', $form);

    $tokens = json_decode($body, true);
    if ($status !== 200 || !is_array($tokens) || !isset($tokens['id_token'])) {
        throw new RuntimeException('Cognito token exchange failed (HTTP ' . $status . '): ' . mb_substr((string) $body, 0, 300));
    }

    return cognito_verify_id_token((string) $tokens['id_token'], (string) $oauth['nonce']);
}

function cognito_verify_id_token(string $idToken, string $expectedNonce): array
{
    $parts = explode('.', $idToken);
    if (count($parts) !== 3) {
        throw new RuntimeException('The ID token is not a JWT.');
    }
    [$encodedHeader, $encodedPayload, $encodedSignature] = $parts;

    $header = json_decode(cognito_base64url_decode($encodedHeader), true);
    $claims = json_decode(cognito_base64url_decode($encodedPayload), true);
    if (!is_array($header) || !is_array($claims)) {
        throw new RuntimeException('The ID token has an invalid header or payload.');
    }
    if (($header['alg'] ?? '') !== 'RS256') {
        throw new RuntimeException('The ID token is not signed with RS256.');
    }

    [$status, $body] = cognito_http_request(cognito_issuer() . '/.well-known/jwks.json');
    $jwks = json_decode($body, true);
    if ($status !== 200 || !is_array($jwks) || !isset($jwks['keys']) || !is_array($jwks['keys'])) {
        throw new RuntimeException('Could not download the Cognito signing keys (HTTP ' . $status . ').');
    }

    $kid = (string) ($header['kid'] ?? '');
    $publicKey = null;
    foreach ($jwks['keys'] as $jwk) {
        if (is_array($jwk) && ($jwk['kty'] ?? '') === 'RSA' && (string) ($jwk['kid'] ?? '') === $kid) {
            $publicKey = cognito_rsa_jwk_to_pem($jwk);
            break;
        }
    }
    if ($publicKey === null) {
        throw new RuntimeException('The ID token was signed with an unknown key.');
    }

    $signature = cognito_base64url_decode($encodedSignature);
    $verified = openssl_verify($encodedHeader . '.' . $encodedPayload, $signature, $publicKey, OPENSSL_ALGO_SHA256);
    if ($verified !== 1) {
        throw new RuntimeException('The ID token signature is invalid.');
    }

    // The token must belong to this pool, this app client, and this login.
    $now = time();
    $leeway = 60; // tolerate a small clock difference between EC2 and Cognito
    if (!isset($claims['exp']) || (int) $claims['exp'] < $now - $leeway) {
        throw new RuntimeException('The ID token has expired.');
    }
    if (isset($claims['nbf']) && (int) $claims['nbf'] > $now + $leeway) {
        throw new RuntimeException('The ID token is not valid yet.');
    }
    if (isset($claims['iat']) && (int) $claims['iat'] > $now + $leeway) {
        throw new RuntimeException('The ID token was issued in the future.');
    }
    if (($claims['iss'] ?? '') !== cognito_issuer()) {
        throw new RuntimeException('The ID token was issued by an unexpected issuer.');
    }

    $audience = $claims['aud'] ?? '';
    if (is_array($audience)) {
        $audience = (string) reset($audience);
    }
    if ((string) $audience !== cognito_client_id()) {
        throw new RuntimeException('The ID token is for a different app client.');
    }
    if (($claims['token_use'] ?? '') !== 'id') {
        throw new RuntimeException('The token is not an ID token.');
    }
    if (!isset($claims['sub']) || (string) $claims['sub'] === '') {
        throw new RuntimeException('The ID token has no subject.');
    }
    if (!isset($claims['nonce']) || !hash_equals($expectedNonce, (string) $claims['nonce'])) {
        throw new RuntimeException('The ID token nonce does not match the sign-in request.');
    }

    // Cognito includes email_verified with the email scope. Only reject it when
    // the claim is explicitly false; some app clients are not allowed to read it.
    if (array_key_exists('email_verified', $claims)
        && $claims['email_verified'] !== true
        && $claims['email_verified'] !== 'true') {
        throw new RuntimeException('The account has no verified email address.');
    }
    if (!isset($claims['email']) || !filter_var((string) $claims['email'], FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('The ID token has no valid email address.');
    }

    return $claims;
}

// JWK (RSA modulus/exponent) -> PEM "SubjectPublicKeyInfo".
// Cognito publishes its keys at /.well-known/jwks.json, and PHP's openssl
// functions accept PEM only, so the few ASN.1 pieces below do the conversion.
function cognito_rsa_jwk_to_pem(array $jwk): string
{
    if (!isset($jwk['n'], $jwk['e'])) {
        throw new RuntimeException('The signing key has no RSA modulus or exponent.');
    }

    $modulus = ltrim(cognito_base64url_decode((string) $jwk['n']), "\0");
    $exponent = ltrim(cognito_base64url_decode((string) $jwk['e']), "\0");
    if ($modulus === '' || $exponent === '') {
        throw new RuntimeException('The signing key is empty.');
    }

    $rsaKey = cognito_asn1_sequence(
        cognito_asn1_integer($modulus),
        cognito_asn1_integer($exponent)
    );
    $algorithm = cognito_asn1_sequence(
        cognito_asn1_tlv(0x06, "\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01"), // OID 1.2.840.113549.1.1.1 (rsaEncryption)
        "\x05\x00" // NULL
    );
    $spki = cognito_asn1_sequence($algorithm, cognito_asn1_tlv(0x03, "\0" . $rsaKey));

    return "-----BEGIN PUBLIC KEY-----\n"
        . chunk_split(base64_encode($spki), 64, "\n")
        . "-----END PUBLIC KEY-----\n";
}

function cognito_asn1_tlv(int $tag, string $value): string
{
    return chr($tag) . cognito_asn1_length(strlen($value)) . $value;
}

function cognito_asn1_length(int $length): string
{
    if ($length < 0x80) {
        return chr($length);
    }

    $bytes = ltrim(pack('N', $length), "\0");
    return chr(0x80 | strlen($bytes)) . $bytes;
}

function cognito_asn1_integer(string $value): string
{
    $value = ltrim($value, "\0");
    if ($value === '') {
        $value = "\0";
    }
    if ((ord($value[0]) & 0x80) === 0x80) {
        $value = "\0" . $value; // keep the number positive
    }
    return cognito_asn1_tlv(0x02, $value);
}

function cognito_asn1_sequence(string ...$parts): string
{
    return cognito_asn1_tlv(0x30, implode('', $parts));
}

// ---------- step 3: keep the local users table in sync ----------

// Cognito is the source of truth for who the user is. The local row exists only
// because capsules and notifications reference users(id). The stable key is the
// Cognito "sub"; the email is updated when the user changes it in Cognito.
function cognito_sync_user(array $claims): array
{
    $sub = (string) $claims['sub'];
    $email = strtolower(trim((string) $claims['email']));

    $user = db_query('SELECT id, email, cognito_sub FROM users WHERE cognito_sub = ?', [$sub])->fetch();
    if ($user) {
        if (strcasecmp((string) $user['email'], $email) !== 0) {
            try {
                db_query('UPDATE users SET email = ? WHERE id = ?', [$email, (int) $user['id']]);
            } catch (PDOException $e) {
                // Another local row already uses the new address; keep the old one.
            }
        }
        return find_user_by_id((int) $user['id'])
            ?? throw new RuntimeException('The signed-in user could not be loaded.');
    }

    // A user who registered with a password before Cognito was introduced is
    // linked to the Cognito account by the verified email on the first sign-in.
    $row = db_query(
        'INSERT INTO users (email, password_hash, cognito_sub)
         VALUES (?, NULL, ?)
         ON CONFLICT (email) DO UPDATE
            SET cognito_sub = COALESCE(users.cognito_sub, EXCLUDED.cognito_sub)
         RETURNING id',
        [$email, $sub]
    )->fetch();

    if (!$row) {
        throw new RuntimeException('The signed-in user could not be created.');
    }

    return find_user_by_id((int) $row['id'])
        ?? throw new RuntimeException('The signed-in user could not be loaded.');
}

// ---------- HTTP ----------

// Small HTTP helper so the app does not depend on the curl extension being
// installed. Returns [status code, response body].
function cognito_http_request(string $url, ?array $form = null): array
{
    if (function_exists('curl_init')) {
        $headers = ['Accept: application/json'];
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ];
        if ($form !== null) {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = http_build_query($form, '', '&', PHP_QUERY_RFC3986);
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        }
        $options[CURLOPT_HTTPHEADER] = $headers;

        $curl = curl_init($url);
        curl_setopt_array($curl, $options);
        $body = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $error = curl_error($curl);
        curl_close($curl);

        if ($body === false) {
            throw new RuntimeException('HTTP request to ' . $url . ' failed: ' . $error);
        }
        return [$status, (string) $body];
    }

    $http = [
        'method' => $form === null ? 'GET' : 'POST',
        'timeout' => 15,
        'ignore_errors' => true,
        'header' => "Accept: application/json\r\n"
            . ($form === null ? '' : "Content-Type: application/x-www-form-urlencoded\r\n"),
    ];
    if ($form !== null) {
        $http['content'] = http_build_query($form, '', '&', PHP_QUERY_RFC3986);
    }

    $body = @file_get_contents($url, false, stream_context_create([
        'http' => $http,
        'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
    ]));
    if ($body === false) {
        throw new RuntimeException('HTTP request to ' . $url . ' failed.');
    }

    $status = 0;
    foreach ($http_response_header ?? [] as $header) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $header, $match)) {
            $status = (int) $match[1];
        }
    }

    return [$status, $body];
}
