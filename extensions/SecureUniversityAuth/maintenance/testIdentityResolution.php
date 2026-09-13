<?php

require_once __DIR__ . '/../../../maintenance/Maintenance.php';

class TestSecureUniversityAuthIdentityResolution extends Maintenance {
    private $assertions = 0;

    public function __construct() {
        parent::__construct();
        $this->addDescription( 'Smoke-test SecureUniversityAuth identity resolution against MediaWiki users.' );
    }

    public function execute() {
        $this->assertExistingRealNameResolvesToPetrStudent();
        $this->assertAmbiguousRealNameDoesNotResolve();
        $this->assertMissingRealNameDoesNotResolve();

        $this->output( 'OK: ' . $this->assertions . " identity resolution assertions passed.\n" );
    }

    private function assertExistingRealNameResolvesToPetrStudent() {
        $user = $this->callPrivateStatic(
            'getExistingUserFromProfileRealName',
            [
                [
                    'sub' => 'secureauth-test-petr-realname',
                    'name' => 'Пётр Студент',
                ],
            ]
        );

        $this->assertUserName( 'PetrStudent', $user, 'unique user_real_name resolves to existing user' );
    }

    private function assertAmbiguousRealNameDoesNotResolve() {
        $realName = 'SecureUniversityAuth Duplicate Real Name';
        $userNames = $this->insertTemporaryDuplicateRealNameUsers( $realName );

        try {
            $user = $this->callPrivateStatic(
                'getExistingUserFromProfileRealName',
                [
                    [
                        'sub' => 'secureauth-test-ambiguous-realname',
                        'name' => $realName,
                    ],
                ]
            );

            $this->assertSame( null, $user, 'ambiguous user_real_name does not resolve' );
        } finally {
            $this->deleteTemporaryUsers( $userNames );
        }
    }

    private function assertMissingRealNameDoesNotResolve() {
        $user = $this->callPrivateStatic(
            'getExistingUserFromProfileRealName',
            [
                [
                    'sub' => 'secureauth-test-missing-realname',
                    'name' => 'SecureUniversityAuth Missing Real Name',
                ],
            ]
        );

        $this->assertSame( null, $user, 'missing user_real_name does not resolve' );
    }

    private function insertTemporaryDuplicateRealNameUsers( $realName ) {
        $suffix = substr( sha1( microtime( true ) . mt_rand() ), 0, 10 );
        $userNames = [
            'SecureAuthCompatA' . $suffix,
            'SecureAuthCompatB' . $suffix,
        ];

        $dbw = wfGetDB( DB_MASTER );
        foreach ( $userNames as $userName ) {
            $dbw->insert(
                'user',
                [
                    'user_name' => $userName,
                    'user_real_name' => $realName,
                    'user_password' => '',
                    'user_newpassword' => '',
                    'user_newpass_time' => null,
                    'user_email' => '',
                    'user_touched' => wfTimestampNow(),
                    'user_token' => md5( $userName ),
                    'user_email_authenticated' => null,
                    'user_email_token' => '',
                    'user_email_token_expires' => null,
                    'user_registration' => wfTimestampNow(),
                    'user_editcount' => 0,
                    'user_password_expires' => null,
                ],
                __METHOD__
            );
        }

        return $userNames;
    }

    private function deleteTemporaryUsers( array $userNames ) {
        wfGetDB( DB_MASTER )->delete(
            'user',
            [ 'user_name' => $userNames ],
            __METHOD__
        );
    }

    private function callPrivateStatic( $methodName, array $args = [] ) {
        $method = new ReflectionMethod( 'SecureUniversityAuth', $methodName );
        $method->setAccessible( true );
        return $method->invokeArgs( null, $args );
    }

    private function assertUserName( $expectedName, $user, $message ) {
        if ( !( $user instanceof User ) || !$user->isLoggedIn() ) {
            $this->fail( $message . ': expected logged-in User ' . $expectedName . ', got no user' );
        }

        $this->assertSame( $expectedName, $user->getName(), $message );
    }

    private function assertSame( $expected, $actual, $message ) {
        if ( $expected !== $actual ) {
            $this->fail(
                $message . ': expected ' . $this->formatValue( $expected ) .
                ', got ' . $this->formatValue( $actual )
            );
        }

        $this->assertions++;
    }

    private function fail( $message ) {
        $this->error( 'FAIL: ' . $message, 1 );
    }

    private function formatValue( $value ) {
        if ( $value instanceof User ) {
            return 'User(' . $value->getName() . ')';
        }
        if ( $value === null ) {
            return 'null';
        }
        if ( is_bool( $value ) ) {
            return $value ? 'true' : 'false';
        }
        return strval( $value );
    }
}

$maintClass = 'TestSecureUniversityAuthIdentityResolution';
require_once RUN_MAINTENANCE_IF_MAIN;
