<?php

class SecureUniversityAuth {
    const OAUTH_SESSION_KEY = 'SecureUniversityAuthOAuth';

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
            $wgSecureUniversityAuthClientId, $wgSecureUniversityAuthRedirectUri;

        $saved = $request->getSession()->get( self::OAUTH_SESSION_KEY );
        if ( !is_array( $saved ) || $request->getVal( 'state' ) !== $saved['state'] ) {
            return Status::newFatal( 'secureuniversityauth-callback-badstate' );
        }

        $code = $request->getVal( 'code' );
        if ( !$code ) {
            return Status::newFatal( 'secureuniversityauth-callback-nocode' );
        }

        $tokenBody = Http::post(
            $wgSecureUniversityAuthTokenUrl,
            [
                'timeout' => 10,
                'postData' => [
                    'grant_type' => 'authorization_code',
                    'client_id' => $wgSecureUniversityAuthClientId,
                    'redirect_uri' => $wgSecureUniversityAuthRedirectUri,
                    'code' => $code,
                    'code_verifier' => $saved['verifier'],
                ],
            ],
            __METHOD__
        );
        if ( $tokenBody === false ) {
            return Status::newFatal( 'secureuniversityauth-callback-tokenfailed' );
        }

        $token = json_decode( $tokenBody, true );
        if ( !is_array( $token ) || !isset( $token['access_token'] ) ) {
            return Status::newFatal( 'secureuniversityauth-callback-badtokenresponse' );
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
            return Status::newFatal( 'secureuniversityauth-callback-createfailed' );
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

        $state = self::loadState();
        $section = self::normalizeSection( $section );

        if ( self::isGlobalAdmin( $actor ) ) {
            if ( $role === 'student' ) {
                self::removeGroups( $target, [ 'teacher', 'editor', 'globaladmin' ] );
                self::removeAllSections( $state, $target->getName() );
                $target->addGroup( 'student' );
            } elseif ( $role === 'teacher' ) {
                $target->addGroup( 'student' );
                $target->addGroup( 'teacher' );
                if ( $section !== '' ) {
                    self::addSection( $state, 'teacherSections', $target->getName(), $section );
                }
            } elseif ( $role === 'globaladmin' ) {
                $target->addGroup( 'student' );
                $target->addGroup( 'globaladmin' );
                $target->addGroup( 'sysop' );
            } elseif ( $role === 'editor' ) {
                if ( $section === '' ) {
                    return Status::newFatal( 'secureuniversityauth-role-sectionrequired' );
                }
                $target->addGroup( 'student' );
                $target->addGroup( 'editor' );
                self::addSection( $state, 'editorSections', $target->getName(), $section );
            } else {
                return Status::newFatal( 'secureuniversityauth-role-badrole' );
            }

            self::saveState( $state );
            return Status::newGood();
        }

        if ( in_array( 'teacher', $actor->getGroups(), true ) && $role === 'editor' ) {
            if ( $section === '' ) {
                return Status::newFatal( 'secureuniversityauth-role-sectionrequired' );
            }
            if ( !self::userCanManageSection( $actor, $section ) ) {
                return Status::newFatal( 'secureuniversityauth-role-sectiondenied' );
            }
            $target->addGroup( 'student' );
            $target->addGroup( 'editor' );
            self::addSection( $state, 'editorSections', $target->getName(), $section );
            self::saveState( $state );
            return Status::newGood();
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

        $state = self::loadState();
        $section = self::normalizeSection( $section );
        $bucket = $role === 'teacher' ? 'teacherSections' : 'editorSections';

        if ( !self::isGlobalAdmin( $actor ) ) {
            if ( $role !== 'editor' || !self::userCanManageSection( $actor, $section ) ) {
                return Status::newFatal( 'secureuniversityauth-role-accessdenied' );
            }
        }

        self::removeSection( $state, $bucket, $target->getName(), $section );
        if ( $role === 'editor' && count( self::getSectionsForUserName( $state, 'editorSections', $target->getName() ) ) === 0 ) {
            $target->removeGroup( 'editor' );
        }
        if ( $role === 'teacher' && count( self::getSectionsForUserName( $state, 'teacherSections', $target->getName() ) ) === 0 ) {
            $target->removeGroup( 'teacher' );
        }
        self::saveState( $state );
        return Status::newGood();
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
        if ( $title->getNamespace() !== NS_MAIN ) {
            return true;
        }

        $groups = $user->getGroups();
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

        $store = self::loadSuggestions();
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
        self::saveSuggestions( $store );

        return Status::newGood( $id );
    }

    public static function reviewSuggestion( User $reviewer, $id, $decision ) {
        $store = self::loadSuggestions();
        foreach ( $store['items'] as &$item ) {
            if ( intval( $item['id'] ) !== intval( $id ) ) {
                continue;
            }
            if ( $item['status'] !== 'pending' ) {
                return Status::newFatal( 'secureuniversityauth-suggestion-alreadyreviewed' );
            }
            if ( !self::userCanManageSection( $reviewer, $item['section'] ) ) {
                return Status::newFatal( 'secureuniversityauth-suggestion-sectiondenied' );
            }

            if ( $decision === 'approve' ) {
                $status = self::applySuggestionToPage( $reviewer, $item );
                if ( !$status->isOK() ) {
                    return $status;
                }
                $item['status'] = 'approved';
            } elseif ( $decision === 'reject' ) {
                $item['status'] = 'rejected';
            } else {
                return Status::newFatal( 'secureuniversityauth-suggestion-baddecision' );
            }

            $item['reviewer'] = $reviewer->getName();
            $item['reviewedAt'] = gmdate( 'c' );
            self::saveSuggestions( $store );
            return Status::newGood();
        }

        return Status::newFatal( 'secureuniversityauth-suggestion-notfound' );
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
        $rawName = isset( $profile['preferred_username'] ) ? $profile['preferred_username'] : $profile['sub'];
        $user = self::getOrCreateUserByName( $rawName, isset( $profile['name'] ) ? $profile['name'] : '' );
        if ( $user && isset( $profile['email'] ) ) {
            $user->setEmail( $profile['email'] );
            $user->saveSettings();
        }
        return $user;
    }

    private static function getOrCreateUserByName( $username, $realName = '' ) {
        $username = self::normalizeUserName( $username );
        $user = User::newFromName( $username, 'creatable' );
        if ( !$user ) {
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
        }
        return $user;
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

        $page = WikiPage::factory( $title );
        $oldContent = $page->getContent();
        $oldText = $oldContent ? (string)ContentHandler::getContentText( $oldContent ) : '';
        $block = "\n\n== Утверждённая предложенная правка ==\n" .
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
        return [
            'teacherSections' => isset( $state['teacherSections'] ) && is_array( $state['teacherSections'] )
                ? $state['teacherSections'] : [],
            'editorSections' => isset( $state['editorSections'] ) && is_array( $state['editorSections'] )
                ? $state['editorSections'] : [],
        ];
    }

    private static function saveState( array $state ) {
        self::writeJsonFile( self::dataFile( 'roles.json' ), $state );
    }

    private static function loadSuggestions() {
        $store = self::readJsonFile( self::dataFile( 'suggestions.json' ) );
        return [
            'nextId' => isset( $store['nextId'] ) ? intval( $store['nextId'] ) : 1,
            'items' => isset( $store['items'] ) && is_array( $store['items'] ) ? $store['items'] : [],
        ];
    }

    private static function saveSuggestions( array $store ) {
        self::writeJsonFile( self::dataFile( 'suggestions.json' ), $store );
    }

    private static function readJsonFile( $file ) {
        if ( !is_file( $file ) ) {
            return [];
        }
        $decoded = json_decode( file_get_contents( $file ), true );
        return is_array( $decoded ) ? $decoded : [];
    }

    private static function writeJsonFile( $file, array $data ) {
        file_put_contents( $file, json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT ) );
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
        $page = str_replace( '_', ' ', $title->getText() );
        foreach ( $sections as $section ) {
            $section = self::normalizeSection( $section );
            if ( $page === $section || strpos( $page, $section . '/' ) === 0 ) {
                return true;
            }
        }
        return false;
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

    private static function randomBase64Url( $bytes ) {
        return self::base64UrlEncode( random_bytes( $bytes ) );
    }

    private static function base64UrlEncode( $value ) {
        return rtrim( strtr( base64_encode( $value ), '+/', '-_' ), '=' );
    }
}
