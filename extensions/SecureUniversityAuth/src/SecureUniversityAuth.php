<?php

class SecureUniversityAuth {
    const OAUTH_SESSION_KEY = 'SecureUniversityAuthOAuth';
    private static $lastUserCreateError = '';

    public static function buildAuthorizationUrl( WebRequest $request ) {
        global $wgSecureUniversityAuthAuthUrl, $wgSecureUniversityAuthClientId,
            $wgSecureUniversityAuthRedirectUri, $wgSecureUniversityAuthScopes;

        $state = self::randomBase64Url( 24 );
        $nonce = self::randomBase64Url( 24 );
        $verifier = self::randomBase64Url( 48 );
        $challenge = self::base64UrlEncode( hash( 'sha256', $verifier, true ) );

        $session = $request->getSession();
        $session->set( self::OAUTH_SESSION_KEY, [
            'state' => $state,
            'nonce' => $nonce,
            'verifier' => $verifier,
        ] );
        $session->persist();

        return $wgSecureUniversityAuthAuthUrl . '?' . http_build_query( [
            'client_id' => $wgSecureUniversityAuthClientId,
            'redirect_uri' => $wgSecureUniversityAuthRedirectUri,
            'response_type' => 'code',
            'scope' => $wgSecureUniversityAuthScopes,
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
        ] );
    }

    public static function completeLogin( WebRequest $request, IContextSource $context ) {
        global $wgSecureUniversityAuthTokenUrl, $wgSecureUniversityAuthUserInfoUrl,
            $wgSecureUniversityAuthClientId, $wgSecureUniversityAuthClientSecret,
            $wgSecureUniversityAuthRedirectUri;

        $saved = $request->getSession()->get( self::OAUTH_SESSION_KEY );
        if ( !is_array( $saved ) || $request->getVal( 'state' ) !== $saved['state'] ) {
            return Status::newFatal( 'secureuniversityauth-callback-badstate' );
        }

        $code = $request->getVal( 'code' );
        if ( !$code ) {
            return Status::newFatal( 'secureuniversityauth-callback-nocode' );
        }

        $tokenPostData = [
            'grant_type' => 'authorization_code',
            'client_id' => $wgSecureUniversityAuthClientId,
            'redirect_uri' => $wgSecureUniversityAuthRedirectUri,
            'code' => $code,
            'code_verifier' => $saved['verifier'],
        ];
        if ( isset( $wgSecureUniversityAuthClientSecret ) && $wgSecureUniversityAuthClientSecret !== '' ) {
            $tokenPostData['client_secret'] = $wgSecureUniversityAuthClientSecret;
        }

        $tokenRequest = MWHttpRequest::factory(
            $wgSecureUniversityAuthTokenUrl,
            [
                'timeout' => 10,
                'method' => 'POST',
                'postData' => http_build_query( $tokenPostData, '', '&' ),
            ],
            __METHOD__
        );
        $tokenRequest->setHeader( 'Content-Type', 'application/x-www-form-urlencoded' );
        $tokenStatus = $tokenRequest->execute();
        $tokenBody = $tokenRequest->getContent();
        if ( !$tokenStatus->isOK() ) {
            return Status::newFatal(
                'secureuniversityauth-callback-tokenfailed',
                self::formatOAuthDebugError( $tokenRequest, $tokenBody )
            );
        }

        $token = json_decode( $tokenBody, true );
        if ( !is_array( $token ) || !isset( $token['access_token'] ) ) {
            return Status::newFatal(
                'secureuniversityauth-callback-badtokenresponse',
                self::formatOAuthDebugError( $tokenRequest, $tokenBody )
            );
        }

        $userInfoRequest = MWHttpRequest::factory(
            $wgSecureUniversityAuthUserInfoUrl,
            [ 'timeout' => 10, 'method' => 'GET' ],
            __METHOD__
        );
        $userInfoRequest->setHeader( 'Authorization', 'Bearer ' . $token['access_token'] );
        $userInfoStatus = $userInfoRequest->execute();
        if ( !$userInfoStatus->isOK() ) {
            return Status::newFatal( 'secureuniversityauth-callback-userinfofailed' );
        }
        $userInfoBody = $userInfoRequest->getContent();

        $profile = json_decode( $userInfoBody, true );
        if ( !is_array( $profile ) || !isset( $profile['sub'] ) ) {
            return Status::newFatal( 'secureuniversityauth-callback-baduserinfo' );
        }

        $user = self::getOrCreateUserFromProfile( $profile );
        if ( !$user ) {
            return Status::newFatal(
                'secureuniversityauth-callback-createfailed',
                self::$lastUserCreateError !== '' ? self::$lastUserCreateError : 'unknown error'
            );
        }

        self::applyLoginRole( $user, $profile );
        self::setSessionUser( $request, $context, $user );
        $request->getSession()->remove( self::OAUTH_SESSION_KEY );

        $status = Status::newGood();
        $status->value = [
            'user' => $user,
            'profile' => $profile,
        ];
        return $status;
    }

    public static function getRoleLabel( User $user ) {
        if ( self::isGlobalAdmin( $user ) ) {
            return 'общий администратор';
        }
        if ( in_array( 'teacher', $user->getGroups(), true ) ) {
            return 'учитель';
        }
        if ( in_array( 'editor', $user->getGroups(), true ) ) {
            return 'редактор';
        }
        if ( $user->isLoggedIn() ) {
            return 'ученик';
        }
        return 'гость';
    }

    public static function isGlobalAdmin( User $user ) {
        $groups = $user->getGroups();
        return in_array( 'globaladmin', $groups, true ) || in_array( 'sysop', $groups, true );
    }

    public static function canManageRoles( User $user ) {
        $groups = $user->getGroups();
        return self::isGlobalAdmin( $user ) || in_array( 'teacher', $groups, true );
    }

    public static function grantRole( User $actor, $targetName, $role, $section = '' ) {
        $target = self::getOrCreateUserByName( $targetName );
        if ( !$target ) {
            return Status::newFatal( 'secureuniversityauth-role-usernotfound' );
        }

        $section = self::normalizeSection( $section );

        if ( self::isGlobalAdmin( $actor ) ) {
            if ( !in_array( $role, [ 'student', 'teacher', 'editor', 'globaladmin' ], true ) ) {
                return Status::newFatal( 'secureuniversityauth-role-badrole' );
            }
            if ( $role === 'editor' && $section === '' ) {
                return Status::newFatal( 'secureuniversityauth-role-sectionrequired' );
            }

            $status = self::updateState( function ( array $state ) use ( $target, $role, $section ) {
                if ( $role === 'student' ) {
                    self::removeAllSections( $state, $target->getName() );
                } elseif ( $role === 'teacher' ) {
                    if ( $section !== '' ) {
                        self::addSection( $state, 'teacherSections', $target->getName(), $section );
                    }
                } elseif ( $role === 'editor' ) {
                    self::addSection( $state, 'editorSections', $target->getName(), $section );
                }

                return [
                    'status' => Status::newGood(),
                    'data' => $state,
                ];
            } );
            if ( $status->isOK() ) {
                self::applyGrantedRoleGroups( $target, $role );
            }

            return $status;
        }

        if ( in_array( 'teacher', $actor->getGroups(), true ) && $role === 'editor' ) {
            if ( $section === '' ) {
                return Status::newFatal( 'secureuniversityauth-role-sectionrequired' );
            }
            if ( !self::userCanManageSection( $actor, $section ) ) {
                return Status::newFatal( 'secureuniversityauth-role-sectiondenied' );
            }

            $status = self::updateState( function ( array $state ) use ( $target, $section ) {
                self::addSection( $state, 'editorSections', $target->getName(), $section );

                return [
                    'status' => Status::newGood(),
                    'data' => $state,
                ];
            } );
            if ( $status->isOK() ) {
                self::applyGrantedRoleGroups( $target, 'editor' );
            }

            return $status;
        }

        return Status::newFatal( 'secureuniversityauth-role-accessdenied' );
    }

    public static function revokeSection( User $actor, $targetName, $role, $section ) {
        $target = User::newFromName( $targetName, 'valid' );
        if ( !$target ) {
            return Status::newFatal( 'secureuniversityauth-role-usernotfound' );
        }
        $target->load();
        if ( !$target->isLoggedIn() ) {
            return Status::newFatal( 'secureuniversityauth-role-usernotfound' );
        }

        $section = self::normalizeSection( $section );
        if ( !in_array( $role, [ 'teacher', 'editor' ], true ) ) {
            return Status::newFatal( 'secureuniversityauth-role-badrole' );
        }
        $bucket = $role === 'teacher' ? 'teacherSections' : 'editorSections';

        if ( !self::isGlobalAdmin( $actor ) ) {
            if ( $role !== 'editor' || !self::userCanManageSection( $actor, $section ) ) {
                return Status::newFatal( 'secureuniversityauth-role-accessdenied' );
            }
        }

        $status = self::updateState( function ( array $state ) use ( $target, $role, $section, $bucket ) {
            self::removeSection( $state, $bucket, $target->getName(), $section );
            $removeGroup = '';
            if ( $role === 'editor' && count( self::getSectionsForUserName( $state, 'editorSections', $target->getName() ) ) === 0 ) {
                $removeGroup = 'editor';
            }
            if ( $role === 'teacher' && count( self::getSectionsForUserName( $state, 'teacherSections', $target->getName() ) ) === 0 ) {
                $removeGroup = 'teacher';
            }

            return [
                'status' => Status::newGood( [ 'removeGroup' => $removeGroup ] ),
                'data' => $state,
            ];
        } );
        if ( $status->isOK() && isset( $status->value['removeGroup'] ) && $status->value['removeGroup'] !== '' ) {
            $target->removeGroup( $status->value['removeGroup'] );
        }

        return $status;
    }

    public static function userCanManageSection( User $user, $section ) {
        if ( self::isGlobalAdmin( $user ) ) {
            return true;
        }
        $section = self::normalizeSection( $section );
        return in_array( $section, self::getSectionsFor( $user, 'teacherSections' ), true );
    }

    public static function userCanEditTitle( User $user, Title $title ) {
        if ( self::isGlobalAdmin( $user ) ) {
            return true;
        }

        $groups = $user->getGroups();
        if ( !in_array( 'teacher', $groups, true ) && !in_array( 'editor', $groups, true ) ) {
            return false;
        }

        if ( $title->getNamespace() !== NS_MAIN ) {
            return false;
        }

        if ( in_array( 'teacher', $groups, true ) ) {
            return self::titleMatchesAnySection( $title, self::getSectionsFor( $user, 'teacherSections' ) );
        }
        if ( in_array( 'editor', $groups, true ) ) {
            return self::titleMatchesAnySection( $title, self::getSectionsFor( $user, 'editorSections' ) );
        }

        return false;
    }

    public static function createSuggestion( User $user, $page, $section, $text ) {
        $page = trim( $page );
        $section = self::normalizeSection( $section );
        $text = trim( $text );

        if ( $page === '' || $section === '' || $text === '' ) {
            return Status::newFatal( 'secureuniversityauth-suggestion-required' );
        }

        $title = Title::newFromText( $page, NS_MAIN );
        if ( !$title ) {
            return Status::newFatal( 'secureuniversityauth-suggestion-badtitle' );
        }
        if ( !self::titleMatchesSection( $title, $section ) ) {
            return Status::newFatal( 'secureuniversityauth-suggestion-sectionmismatch' );
        }

        return self::updateSuggestions( function ( array $store ) use ( $title, $section, $text, $user ) {
            $id = $store['nextId'];
            $store['nextId']++;
            $store['items'][] = [
                'id' => $id,
                'page' => $title->getPrefixedText(),
                'section' => $section,
                'text' => $text,
                'status' => 'pending',
                'author' => $user->isLoggedIn() ? $user->getName() : 'Anonymous',
                'createdAt' => gmdate( 'c' ),
                'reviewer' => '',
                'reviewedAt' => '',
            ];

            return [
                'status' => Status::newGood( $id ),
                'data' => $store,
            ];
        } );
    }

    public static function reviewSuggestion( User $reviewer, $id, $decision ) {
        return self::updateSuggestions( function ( array $store ) use ( $reviewer, $id, $decision ) {
            foreach ( $store['items'] as $index => $item ) {
                if ( intval( $item['id'] ) !== intval( $id ) ) {
                    continue;
                }
                if ( $item['status'] !== 'pending' ) {
                    return [
                        'status' => Status::newFatal( 'secureuniversityauth-suggestion-alreadyreviewed' ),
                        'data' => $store,
                        'save' => false,
                    ];
                }

                $title = Title::newFromText( $item['page'], NS_MAIN );
                if ( !$title ) {
                    return [
                        'status' => Status::newFatal( 'secureuniversityauth-suggestion-badtitle' ),
                        'data' => $store,
                        'save' => false,
                    ];
                }
                if ( !self::titleMatchesSection( $title, $item['section'] ) ) {
                    return [
                        'status' => Status::newFatal( 'secureuniversityauth-suggestion-sectionmismatch' ),
                        'data' => $store,
                        'save' => false,
                    ];
                }
                if ( !self::userCanManageSection( $reviewer, $item['section'] ) ) {
                    return [
                        'status' => Status::newFatal( 'secureuniversityauth-suggestion-sectiondenied' ),
                        'data' => $store,
                        'save' => false,
                    ];
                }

                if ( $decision === 'approve' ) {
                    $status = self::applySuggestionToPage( $reviewer, $item );
                    if ( !$status->isOK() ) {
                        return [
                            'status' => $status,
                            'data' => $store,
                            'save' => false,
                        ];
                    }
                    $store['items'][$index]['status'] = 'approved';
                } elseif ( $decision === 'reject' ) {
                    $store['items'][$index]['status'] = 'rejected';
                } else {
                    return [
                        'status' => Status::newFatal( 'secureuniversityauth-suggestion-baddecision' ),
                        'data' => $store,
                        'save' => false,
                    ];
                }

                $store['items'][$index]['reviewer'] = $reviewer->getName();
                $store['items'][$index]['reviewedAt'] = gmdate( 'c' );

                return [
                    'status' => Status::newGood(),
                    'data' => $store,
                ];
            }

            return [
                'status' => Status::newFatal( 'secureuniversityauth-suggestion-notfound' ),
                'data' => $store,
                'save' => false,
            ];
        } );
    }

    public static function getStateForDisplay() {
        return self::loadState();
    }

    public static function getSuggestionsForDisplay() {
        return self::loadSuggestions();
    }

    public static function getSectionsFor( User $user, $bucket ) {
        $state = self::loadState();
        return self::getSectionsForUserName( $state, $bucket, $user->getName() );
    }

    private static function getOrCreateUserFromProfile( array $profile ) {
        self::$lastUserCreateError = '';
        $realName = isset( $profile['name'] ) ? $profile['name'] : '';
        $rawName = self::chooseProfileUserName( $profile );
        $user = self::getOrCreateUserByName( $rawName, $realName );
        if ( !$user ) {
            $firstError = self::$lastUserCreateError;
            $fallbackName = 'ItmoUser_' . substr( sha1( $profile['sub'] ), 0, 12 );
            $user = self::getOrCreateUserByName( $fallbackName, $realName );
            if ( !$user ) {
                self::$lastUserCreateError = $firstError . '; fallback failed: ' .
                    self::$lastUserCreateError . '; profile keys: ' . implode( ',', array_keys( $profile ) );
                return null;
            }
        }
        if ( $user && isset( $profile['email'] ) ) {
            $user->setEmail( $profile['email'] );
            $user->saveSettings();
        }
        return $user;
    }

    private static function getOrCreateUserByName( $username, $realName = '' ) {
        $rawUsername = $username;
        $username = self::normalizeUserName( $rawUsername );
        if ( strlen( $username ) > 255 ) {
            $username = substr( $username, 0, 255 );
        }

        $user = User::newFromName( $username, 'creatable' );
        if ( !$user ) {
            self::$lastUserCreateError = 'invalid wiki username; raw=' .
                self::debugValue( $rawUsername ) . '; normalized=' . self::debugValue( $username );
            return null;
        }

        $user->load();
        if ( $user->isLoggedIn() ) {
            return $user;
        }

        $params = [];
        if ( $realName !== '' ) {
            $params['real_name'] = $realName;
        }
        $user = User::createNew( $username, $params );
        if ( $user ) {
            $user->load();
        } else {
            self::$lastUserCreateError = 'User::createNew failed; raw=' .
                self::debugValue( $rawUsername ) . '; normalized=' . self::debugValue( $username );
        }
        return $user;
    }

    private static function chooseProfileUserName( array $profile ) {
        foreach ( [ 'preferred_username', 'nickname', 'email', 'name', 'sub' ] as $field ) {
            if ( isset( $profile[$field] ) && trim( strval( $profile[$field] ) ) !== '' ) {
                return $profile[$field];
            }
        }
        return $profile['sub'];
    }

    private static function applyLoginRole( User $user, array $profile ) {
        $user->addGroup( 'student' );
        if ( isset( $profile['itmo_role'] ) && $profile['itmo_role'] === 'globaladmin' ) {
            $user->addGroup( 'globaladmin' );
            $user->addGroup( 'sysop' );
        }
    }

    private static function setSessionUser( WebRequest $request, IContextSource $context, User $user ) {
        $session = $request->getSession();
        $delay = $session->delaySave();

        $session->resetId();
        $session->resetAllTokens();
        if ( $session->canSetUser() ) {
            $session->setUser( $user );
        }
        $session->setRememberUser( false );
        $session->set( 'AuthManager:lastAuthId', $user->getId() );
        $session->set( 'AuthManager:lastAuthTimestamp', time() );
        $session->persist();

        Wikimedia\ScopedCallback::consume( $delay );

        $context->setUser( $user );
        Hooks::run( 'UserLoggedIn', [ $user ] );
    }

    private static function applySuggestionToPage( User $reviewer, array $item ) {
        $title = Title::newFromText( $item['page'], NS_MAIN );
        if ( !$title ) {
            return Status::newFatal( 'secureuniversityauth-suggestion-badtitle' );
        }
        if ( !self::titleMatchesSection( $title, $item['section'] ) ) {
            return Status::newFatal( 'secureuniversityauth-suggestion-sectionmismatch' );
        }

        $page = WikiPage::factory( $title );
        $oldContent = $page->getContent();
        $oldText = $oldContent ? (string)ContentHandler::getContentText( $oldContent ) : '';
        $marker = self::suggestionMarker( $item['id'] );
        if ( strpos( $oldText, $marker ) !== false ) {
            return Status::newGood();
        }

        $block = "\n\n" . $marker . "\n" .
            "== Утверждённая предложенная правка ==\n" .
            "Секция: " . $item['section'] . "\n\n" .
            $item['text'] . "\n";
        $newText = rtrim( $oldText ) . $block;
        $content = ContentHandler::makeContent( $newText, $title );
        $flags = $title->exists() ? EDIT_UPDATE : EDIT_NEW;

        return $page->doEditContent(
            $content,
            'SecureUniversityAuth: approved suggestion #' . $item['id'] .
                ' from ' . $item['author'],
            $flags,
            false,
            $reviewer
        );
    }

    private static function applyGrantedRoleGroups( User $target, $role ) {
        if ( $role === 'student' ) {
            self::removeGroups( $target, [ 'teacher', 'editor', 'globaladmin', 'sysop' ] );
            $target->addGroup( 'student' );
        } elseif ( $role === 'teacher' ) {
            $target->addGroup( 'student' );
            $target->addGroup( 'teacher' );
        } elseif ( $role === 'globaladmin' ) {
            $target->addGroup( 'student' );
            $target->addGroup( 'globaladmin' );
            $target->addGroup( 'sysop' );
        } elseif ( $role === 'editor' ) {
            $target->addGroup( 'student' );
            $target->addGroup( 'editor' );
        }
    }

    private static function suggestionMarker( $id ) {
        return '<!-- SecureUniversityAuth suggestion #' . intval( $id ) . ' -->';
    }

    private static function dataFile( $name ) {
        global $wgSecureUniversityAuthDataDir;
        $dir = $wgSecureUniversityAuthDataDir ?: '/var/www/secureauth';
        if ( !is_dir( $dir ) ) {
            wfMkdirParents( $dir );
        }
        return rtrim( $dir, '/' ) . '/' . $name;
    }

    private static function loadState() {
        $state = self::readJsonFile( self::dataFile( 'roles.json' ) );
        return self::normalizeStateStore( $state );
    }

    private static function loadSuggestions() {
        $store = self::readJsonFile( self::dataFile( 'suggestions.json' ) );
        return self::normalizeSuggestionsStore( $store );
    }

    private static function normalizeStateStore( array $state ) {
        return [
            'teacherSections' => isset( $state['teacherSections'] ) && is_array( $state['teacherSections'] )
                ? $state['teacherSections'] : [],
            'editorSections' => isset( $state['editorSections'] ) && is_array( $state['editorSections'] )
                ? $state['editorSections'] : [],
        ];
    }

    private static function normalizeSuggestionsStore( array $store ) {
        return [
            'nextId' => isset( $store['nextId'] ) ? intval( $store['nextId'] ) : 1,
            'items' => isset( $store['items'] ) && is_array( $store['items'] ) ? $store['items'] : [],
        ];
    }

    private static function updateState( callable $callback ) {
        return self::updateJsonFile( 'roles.json', [ __CLASS__, 'normalizeStateStore' ], $callback );
    }

    private static function updateSuggestions( callable $callback ) {
        return self::updateJsonFile( 'suggestions.json', [ __CLASS__, 'normalizeSuggestionsStore' ], $callback );
    }

    private static function readJsonFile( $file ) {
        if ( !is_file( $file ) ) {
            return [];
        }
        $handle = fopen( $file, 'r' );
        if ( !$handle ) {
            return [];
        }
        if ( !flock( $handle, LOCK_SH ) ) {
            fclose( $handle );
            return [];
        }
        $contents = stream_get_contents( $handle );
        flock( $handle, LOCK_UN );
        fclose( $handle );

        $decoded = json_decode( $contents, true );
        return is_array( $decoded ) ? $decoded : [];
    }

    private static function updateJsonFile( $name, callable $normalizer, callable $callback ) {
        $file = self::dataFile( $name );
        $handle = fopen( $file, 'c+' );
        if ( !$handle ) {
            return Status::newFatal( 'secureuniversityauth-storage-error' );
        }
        if ( !flock( $handle, LOCK_EX ) ) {
            fclose( $handle );
            return Status::newFatal( 'secureuniversityauth-storage-error' );
        }

        rewind( $handle );
        $decoded = json_decode( stream_get_contents( $handle ), true );
        $data = call_user_func( $normalizer, is_array( $decoded ) ? $decoded : [] );
        $result = $callback( $data );

        if ( !is_array( $result ) || !isset( $result['status'] ) || !isset( $result['data'] ) ) {
            flock( $handle, LOCK_UN );
            fclose( $handle );
            return Status::newFatal( 'secureuniversityauth-storage-error' );
        }

        $save = !isset( $result['save'] ) || $result['save'];
        if ( $save && !self::writeJsonToLockedHandle( $handle, $result['data'] ) ) {
            flock( $handle, LOCK_UN );
            fclose( $handle );
            return Status::newFatal( 'secureuniversityauth-storage-error' );
        }

        flock( $handle, LOCK_UN );
        fclose( $handle );

        return $result['status'];
    }

    private static function writeJsonToLockedHandle( $handle, array $data ) {
        $encoded = json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT );
        if ( $encoded === false ) {
            return false;
        }
        $encoded .= "\n";

        if ( !ftruncate( $handle, 0 ) ) {
            return false;
        }
        rewind( $handle );

        $remaining = $encoded;
        while ( $remaining !== '' ) {
            $written = fwrite( $handle, $remaining );
            if ( $written === false || $written === 0 ) {
                return false;
            }
            $remaining = substr( $remaining, $written );
        }

        return fflush( $handle );
    }

    private static function addSection( array &$state, $bucket, $username, $section ) {
        if ( !isset( $state[$bucket][$username] ) || !is_array( $state[$bucket][$username] ) ) {
            $state[$bucket][$username] = [];
        }
        if ( !in_array( $section, $state[$bucket][$username], true ) ) {
            $state[$bucket][$username][] = $section;
        }
    }

    private static function removeSection( array &$state, $bucket, $username, $section ) {
        if ( !isset( $state[$bucket][$username] ) ) {
            return;
        }
        $state[$bucket][$username] = array_values( array_diff( $state[$bucket][$username], [ $section ] ) );
        if ( count( $state[$bucket][$username] ) === 0 ) {
            unset( $state[$bucket][$username] );
        }
    }

    private static function removeAllSections( array &$state, $username ) {
        unset( $state['teacherSections'][$username] );
        unset( $state['editorSections'][$username] );
    }

    private static function getSectionsForUserName( array $state, $bucket, $username ) {
        if ( !isset( $state[$bucket][$username] ) || !is_array( $state[$bucket][$username] ) ) {
            return [];
        }
        return $state[$bucket][$username];
    }

    private static function titleMatchesAnySection( Title $title, array $sections ) {
        foreach ( $sections as $section ) {
            if ( self::titleMatchesSection( $title, $section ) ) {
                return true;
            }
        }
        return false;
    }

    private static function titleMatchesSection( Title $title, $section ) {
        $page = str_replace( '_', ' ', $title->getText() );
        $section = self::normalizeSection( $section );

        return $section !== '' && ( $page === $section || strpos( $page, $section . '/' ) === 0 );
    }

    private static function removeGroups( User $user, array $groups ) {
        $current = $user->getGroups();
        foreach ( $groups as $group ) {
            if ( in_array( $group, $current, true ) ) {
                $user->removeGroup( $group );
            }
        }
    }

    private static function normalizeSection( $section ) {
        return trim( str_replace( '_', ' ', $section ) );
    }

    private static function normalizeUserName( $username ) {
        $username = preg_replace( '/[^A-Za-z0-9 _.-]/', ' ', $username );
        $username = trim( preg_replace( '/\s+/', ' ', $username ) );
        if ( $username === '' ) {
            $username = 'ItmoUser' . substr( sha1( microtime( true ) ), 0, 8 );
        }
        return ucfirst( $username );
    }

    private static function formatOAuthDebugError( MWHttpRequest $request, $body ) {
        $httpStatus = $request->getStatus();
        $prefix = $httpStatus ? 'HTTP ' . intval( $httpStatus ) . ': ' : '';
        $decoded = json_decode( $body, true );

        if ( is_array( $decoded ) ) {
            foreach ( [ 'access_token', 'refresh_token', 'id_token', 'client_secret', 'code' ] as $key ) {
                if ( isset( $decoded[$key] ) ) {
                    $decoded[$key] = '[redacted]';
                }
            }
            $encoded = json_encode( $decoded, JSON_UNESCAPED_UNICODE );
            return $prefix . ( $encoded !== false ? $encoded : 'unprintable JSON response' );
        }

        $body = trim( preg_replace( '/\s+/', ' ', strval( $body ) ) );
        if ( $body === '' ) {
            return $prefix . 'empty response';
        }
        return $prefix . substr( $body, 0, 500 );
    }

    private static function debugValue( $value ) {
        $value = trim( preg_replace( '/\s+/', ' ', strval( $value ) ) );
        if ( strlen( $value ) > 120 ) {
            return substr( $value, 0, 120 ) . '...';
        }
        return $value;
    }

    private static function randomBase64Url( $bytes ) {
        return self::base64UrlEncode( random_bytes( $bytes ) );
    }

    private static function base64UrlEncode( $value ) {
        return rtrim( strtr( base64_encode( $value ), '+/', '-_' ), '=' );
    }
}
