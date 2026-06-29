<?php

session_start();

const REALM_PATH = '/auth/realms/itmo';

function base64url_encode_mock( $value ) {
    return rtrim( strtr( base64_encode( $value ), '+/', '-_' ), '=' );
}

function json_response( $data, $status = 200 ) {
    http_response_code( $status );
    header( 'Content-Type: application/json; charset=utf-8' );
    echo json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
    exit;
}

function html_response( $html ) {
    header( 'Content-Type: text/html; charset=utf-8' );
    echo $html;
    exit;
}

function redirect_to( $url ) {
    header( 'Location: ' . $url, true, 302 );
    exit;
}

function authorization_header() {
    if ( isset( $_SERVER['HTTP_AUTHORIZATION'] ) ) {
        return $_SERVER['HTTP_AUTHORIZATION'];
    }
    if ( isset( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) ) {
        return $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
    }
    if ( function_exists( 'apache_request_headers' ) ) {
        foreach ( apache_request_headers() as $name => $value ) {
            if ( strtolower( $name ) === 'authorization' ) {
                return $value;
            }
        }
    }
    return '';
}

function users() {
    return [
        'admin' => [
            'sub' => 'mock-itmo-admin',
            'preferred_username' => 'ItmoAdmin',
            'name' => 'Администратор ITMO Wiki',
            'given_name' => 'Администратор',
            'family_name' => 'ITMO Wiki',
            'email' => 'admin@itmo.mock',
            'itmo_role' => 'globaladmin',
        ],
        'ivan' => [
            'sub' => 'mock-itmo-ivan',
            'preferred_username' => 'IvanStudent',
            'name' => 'Иван Студент',
            'given_name' => 'Иван',
            'family_name' => 'Студент',
            'email' => 'ivan@student.itmo.mock',
            'itmo_role' => 'student',
        ],
        'petr' => [
            'sub' => 'mock-itmo-petr',
            'preferred_username' => 'PetrStudent',
            'name' => 'Пётр Студент',
            'given_name' => 'Пётр',
            'family_name' => 'Студент',
            'email' => 'petr@student.itmo.mock',
            'itmo_role' => 'student',
        ],
        'andrey' => [
            'sub' => 'mock-itmo-andrey',
            'preferred_username' => 'AndreyTeacherCandidate',
            'name' => 'Андрей Сергеевич',
            'given_name' => 'Андрей',
            'family_name' => 'Сергеевич',
            'email' => 'andrey@itmo.mock',
            'itmo_role' => 'student',
        ],
    ];
}

function codes_file() {
    return sys_get_temp_dir() . '/mock-myitmo-codes.json';
}

function load_codes() {
    $file = codes_file();
    if ( !is_file( $file ) ) {
        return [];
    }

    $decoded = json_decode( file_get_contents( $file ), true );
    return is_array( $decoded ) ? $decoded : [];
}

function save_codes( $codes ) {
    file_put_contents( codes_file(), json_encode( $codes, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT ) );
}

function external_base() {
    $host = isset( $_SERVER['HTTP_HOST'] ) ? $_SERVER['HTTP_HOST'] : 'localhost:8081';
    return 'http://' . $host;
}

function token_claims( $user ) {
    return [
        'iss' => external_base() . REALM_PATH,
        'aud' => 'wiki-mediawiki-local',
        'sub' => $user['sub'],
        'preferred_username' => $user['preferred_username'],
        'name' => $user['name'],
        'given_name' => $user['given_name'],
        'family_name' => $user['family_name'],
        'email' => $user['email'],
        'itmo_role' => $user['itmo_role'],
        'iat' => time(),
        'exp' => time() + 3600,
    ];
}

$path = parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH );

if ( $path === '/.well-known/openid-configuration' || $path === REALM_PATH . '/.well-known/openid-configuration' ) {
    $base = external_base() . REALM_PATH;
    json_response( [
        'issuer' => $base,
        'authorization_endpoint' => $base . '/protocol/openid-connect/auth',
        'token_endpoint' => $base . '/protocol/openid-connect/token',
        'userinfo_endpoint' => $base . '/protocol/openid-connect/userinfo',
        'jwks_uri' => $base . '/protocol/openid-connect/certs',
        'response_types_supported' => [ 'code' ],
        'grant_types_supported' => [ 'authorization_code' ],
        'scopes_supported' => [ 'openid', 'profile', 'email', 'roles' ],
        'claims_supported' => [
            'sub',
            'preferred_username',
            'name',
            'given_name',
            'family_name',
            'email',
            'itmo_role',
        ],
        'code_challenge_methods_supported' => [ 'S256' ],
    ] );
}

if ( $path === '/' ) {
    html_response(
        '<!doctype html><meta charset="utf-8"><title>Mock MyITMO</title>' .
        '<h1>Mock MyITMO / ITMO ID</h1>' .
        '<p>Это локальная заглушка авторизации. Вход начинается из MediaWiki.</p>'
    );
}

if ( $path === REALM_PATH . '/protocol/openid-connect/auth' ) {
    $params = $_GET;
    if ( $_SERVER['REQUEST_METHOD'] === 'POST' ) {
        $params = $_POST;
        $allUsers = users();
        $userKey = isset( $params['mock_user'] ) ? $params['mock_user'] : '';
        if ( !isset( $allUsers[$userKey] ) ) {
            html_response( '<p>Неизвестный mock-пользователь.</p>' );
        }

        $code = base64url_encode_mock( random_bytes( 24 ) );
        $codes = load_codes();
        $codes[$code] = [
            'user' => $allUsers[$userKey],
            'client_id' => isset( $params['client_id'] ) ? $params['client_id'] : '',
            'redirect_uri' => isset( $params['redirect_uri'] ) ? $params['redirect_uri'] : '',
            'scope' => isset( $params['scope'] ) ? $params['scope'] : '',
            'state' => isset( $params['state'] ) ? $params['state'] : '',
            'nonce' => isset( $params['nonce'] ) ? $params['nonce'] : '',
            'code_challenge' => isset( $params['code_challenge'] ) ? $params['code_challenge'] : '',
            'expires' => time() + 300,
        ];
        save_codes( $codes );

        $redirect = $codes[$code]['redirect_uri'];
        $separator = strpos( $redirect, '?' ) === false ? '?' : '&';
        redirect_to( $redirect . $separator . http_build_query( [
            'code' => $code,
            'state' => $codes[$code]['state'],
        ] ) );
    }

    $hidden = '';
    foreach ( [
        'client_id',
        'redirect_uri',
        'response_type',
        'scope',
        'state',
        'nonce',
        'code_challenge',
        'code_challenge_method',
    ] as $key ) {
        $value = isset( $params[$key] ) ? $params[$key] : '';
        $hidden .= '<input type="hidden" name="' . htmlspecialchars( $key ) . '" value="' .
            htmlspecialchars( $value, ENT_QUOTES ) . '">';
    }

    $buttons = '';
    foreach ( users() as $key => $user ) {
        $label = $user['name'] . ' (' . $user['preferred_username'] . ', ' . $user['itmo_role'] . ')';
        $buttons .= '<button name="mock_user" value="' . htmlspecialchars( $key ) . '">' .
            htmlspecialchars( $label ) . '</button>';
    }

    html_response(
        '<!doctype html><meta charset="utf-8"><title>Mock MyITMO Login</title>' .
        '<style>body{font-family:sans-serif;max-width:760px;margin:40px auto;padding:0 16px}' .
        'button{display:block;width:100%;margin:10px 0;padding:12px;text-align:left}</style>' .
        '<h1>Вход через Mock MyITMO</h1>' .
        '<p>Все обычные пользователи из ITMO ID приходят как ученики. Встроенный администратор нужен для первичной настройки ролей в MediaWiki.</p>' .
        '<form method="post">' . $hidden . $buttons . '</form>'
    );
}

if ( $path === REALM_PATH . '/protocol/openid-connect/token' ) {
    if ( $_SERVER['REQUEST_METHOD'] !== 'POST' ) {
        json_response( [ 'error' => 'method_not_allowed' ], 405 );
    }

    $code = isset( $_POST['code'] ) ? $_POST['code'] : '';
    $codes = load_codes();
    if ( !isset( $codes[$code] ) || $codes[$code]['expires'] < time() ) {
        json_response( [ 'error' => 'invalid_grant' ], 400 );
    }

    $entry = $codes[$code];
    if ( isset( $_POST['client_id'] ) && $_POST['client_id'] !== $entry['client_id'] ) {
        json_response( [ 'error' => 'invalid_client' ], 400 );
    }
    if ( isset( $_POST['redirect_uri'] ) && $_POST['redirect_uri'] !== $entry['redirect_uri'] ) {
        json_response( [ 'error' => 'invalid_grant', 'error_description' => 'redirect_uri mismatch' ], 400 );
    }

    if ( $entry['code_challenge'] !== '' ) {
        $verifier = isset( $_POST['code_verifier'] ) ? $_POST['code_verifier'] : '';
        $expected = base64url_encode_mock( hash( 'sha256', $verifier, true ) );
        if ( !hash_equals( $entry['code_challenge'], $expected ) ) {
            json_response( [ 'error' => 'invalid_grant', 'error_description' => 'bad PKCE verifier' ], 400 );
        }
    }

    unset( $codes[$code] );
    save_codes( $codes );

    $claims = token_claims( $entry['user'] );
    $accessToken = base64url_encode_mock( json_encode( $claims, JSON_UNESCAPED_UNICODE ) );
    $idToken = base64url_encode_mock( json_encode( $claims + [ 'nonce' => $entry['nonce'] ], JSON_UNESCAPED_UNICODE ) );

    json_response( [
        'access_token' => $accessToken,
        'id_token' => $idToken,
        'expires_in' => 3600,
        'token_type' => 'Bearer',
        'scope' => $entry['scope'],
    ] );
}

if ( $path === REALM_PATH . '/protocol/openid-connect/userinfo' ) {
    $header = authorization_header();
    if ( !preg_match( '/^Bearer\s+(.+)$/', $header, $matches ) ) {
        json_response( [ 'error' => 'missing_token' ], 401 );
    }

    $payload = base64_decode( strtr( $matches[1], '-_', '+/' ) );
    $claims = json_decode( $payload, true );
    if ( !is_array( $claims ) || !isset( $claims['sub'] ) || $claims['exp'] < time() ) {
        json_response( [ 'error' => 'invalid_token' ], 401 );
    }

    json_response( $claims );
}

if ( $path === REALM_PATH . '/protocol/openid-connect/certs' ) {
    json_response( [ 'keys' => [] ] );
}

json_response( [ 'error' => 'not_found', 'path' => $path ], 404 );
