<?php

class SpecialUniversityRoles extends SpecialPage {
    const TOKEN_SALT = 'SecureUniversityAuthRoles';

    public function __construct() {
        parent::__construct( 'UniversityRoles' );
    }

    public function execute( $par ) {
        $this->setHeaders();

        $user = $this->getUser();
        if ( !SecureUniversityAuth::canManageRoles( $user ) ) {
            $this->getOutput()->addWikiMsg( 'secureuniversityauth-role-noaccess' );
            return;
        }

        if ( $this->getRequest()->wasPosted() ) {
            $this->handlePost();
        }

        $this->showForms();
        $this->showAssignments();
    }

    private function handlePost() {
        $request = $this->getRequest();
        if ( !$this->getUser()->matchEditToken( $request->getVal( 'token' ), self::TOKEN_SALT ) ) {
            $this->showStatus( Status::newFatal( 'secureuniversityauth-login-badtoken' ) );
            return;
        }

        $action = $request->getText( 'role_action' );
        if ( $action === 'grant' ) {
            $status = SecureUniversityAuth::grantRole(
                $this->getUser(),
                $request->getText( 'target_user' ),
                $request->getText( 'role' ),
                $request->getText( 'section' )
            );
            $this->showStatus( $status );
        } elseif ( $action === 'revoke_section' ) {
            $status = SecureUniversityAuth::revokeSection(
                $this->getUser(),
                $request->getText( 'target_user' ),
                $request->getText( 'role' ),
                $request->getText( 'section' )
            );
            $this->showStatus( $status );
        }
    }

    private function showForms() {
        $out = $this->getOutput();
        $token = $this->getUser()->getEditToken( self::TOKEN_SALT );
        $isAdmin = SecureUniversityAuth::isGlobalAdmin( $this->getUser() );
        $roleOptions = $isAdmin
            ? [
                'student' => $this->msg( 'secureuniversityauth-role-student' )->text(),
                'teacher' => $this->msg( 'secureuniversityauth-role-teacher' )->text(),
                'editor' => $this->msg( 'secureuniversityauth-role-editor' )->text(),
                'globaladmin' => $this->msg( 'secureuniversityauth-role-globaladmin' )->text(),
            ]
            : [
                'editor' => $this->msg( 'secureuniversityauth-role-editor' )->text(),
            ];

        $roleSelect = Html::openElement( 'select', [ 'name' => 'role' ] );
        foreach ( $roleOptions as $value => $label ) {
            $roleSelect .= Html::element( 'option', [ 'value' => $value ], $label );
        }
        $roleSelect .= Html::closeElement( 'select' );

        $out->addWikiMsg( 'secureuniversityauth-role-intro' );
        $out->addHTML(
            Html::openElement( 'form', [ 'method' => 'post', 'class' => 'secureauth-form' ] ) .
            Html::hidden( 'token', $token ) .
            Html::hidden( 'role_action', 'grant' ) .
            Html::rawElement(
                'p',
                [],
                Html::element( 'label', [], $this->msg( 'secureuniversityauth-role-target' )->text() ) .
                '<br>' .
                Html::element( 'input', [ 'name' => 'target_user', 'required' => 'required', 'placeholder' => 'IvanStudent' ] )
            ) .
            Html::rawElement(
                'p',
                [],
                Html::element( 'label', [], $this->msg( 'secureuniversityauth-role-role' )->text() ) .
                '<br>' .
                $roleSelect
            ) .
            Html::rawElement(
                'p',
                [],
                Html::element( 'label', [], $this->msg( 'secureuniversityauth-role-section' )->text() ) .
                '<br>' .
                Html::element( 'input', [ 'name' => 'section', 'placeholder' => 'DiscreteMath' ] )
            ) .
            Html::rawElement(
                'p',
                [],
                Html::element(
                    'button',
                    [ 'type' => 'submit', 'class' => 'mw-ui-button mw-ui-progressive' ],
                    $this->msg( 'secureuniversityauth-role-submit' )->text()
                )
            ) .
            Html::closeElement( 'form' )
        );
    }

    private function showAssignments() {
        $state = SecureUniversityAuth::getStateForDisplay();
        $this->getOutput()->addHTML( Html::element( 'h2', [], $this->msg( 'secureuniversityauth-role-current' )->text() ) );
        $this->renderBucket( 'teacher', 'teacherSections', $state );
        $this->renderBucket( 'editor', 'editorSections', $state );
    }

    private function renderBucket( $role, $bucket, array $state ) {
        $out = $this->getOutput();
        $token = $this->getUser()->getEditToken( self::TOKEN_SALT );
        $rows = isset( $state[$bucket] ) ? $state[$bucket] : [];

        $out->addHTML( Html::element( 'h3', [], $this->msg( 'secureuniversityauth-role-' . $role )->text() ) );
        if ( count( $rows ) === 0 ) {
            $out->addHTML( Html::element( 'p', [], $this->msg( 'secureuniversityauth-role-empty' )->text() ) );
            return;
        }

        $html = Html::openElement( 'ul' );
        foreach ( $rows as $username => $sections ) {
            foreach ( $sections as $section ) {
                if ( !SecureUniversityAuth::isGlobalAdmin( $this->getUser() ) &&
                    !SecureUniversityAuth::userCanManageSection( $this->getUser(), $section )
                ) {
                    continue;
                }

                $html .= Html::rawElement(
                    'li',
                    [],
                    htmlspecialchars( $username . ' -> ' . $section ) .
                    ' ' .
                    Html::openElement( 'form', [ 'method' => 'post', 'style' => 'display:inline' ] ) .
                    Html::hidden( 'token', $token ) .
                    Html::hidden( 'role_action', 'revoke_section' ) .
                    Html::hidden( 'target_user', $username ) .
                    Html::hidden( 'role', $role ) .
                    Html::hidden( 'section', $section ) .
                    Html::element(
                        'button',
                        [ 'type' => 'submit' ],
                        $this->msg( 'secureuniversityauth-role-revoke' )->text()
                    ) .
                    Html::closeElement( 'form' )
                );
            }
        }
        $html .= Html::closeElement( 'ul' );
        $out->addHTML( $html );
    }

    private function showStatus( Status $status ) {
        if ( $status->isOK() ) {
            $this->getOutput()->wrapWikiMsg(
                "<div class=\"successbox\">\n$1\n</div><div class=\"visualClear\"></div>",
                'secureuniversityauth-role-saved'
            );
        } else {
            $this->getOutput()->addHTML(
                Html::rawElement( 'div', [ 'class' => 'errorbox' ], htmlspecialchars( $status->getWikiText() ) ) .
                Html::element( 'div', [ 'class' => 'visualClear' ], '' )
            );
        }
    }
}
