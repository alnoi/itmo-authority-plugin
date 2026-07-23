<?php

class SpecialUniversityLogin extends SpecialPage {
    public function __construct() {
        parent::__construct( 'UniversityLogin' );
    }

    public function execute( $par ) {
        $this->setHeaders();

        if ( $this->getRequest()->getCheck( 'start' ) ) {
            $this->getOutput()->redirect(
                SecureUniversityAuth::buildAuthorizationUrl( $this->getRequest() )
            );
            return;
        }

        $out = $this->getOutput();
        $user = $this->getUser();
        $out->addWikiMsg( 'secureuniversityauth-login-intro' );

        if ( $user->isLoggedIn() ) {
            $out->wrapWikiMsg(
                "<div class=\"successbox\">\n$1\n</div><div class=\"visualClear\"></div>",
                [ 'secureuniversityauth-login-current-user', $user->getName(), SecureUniversityAuth::getRoleLabel( $user ) ]
            );
        }

        $out->addHTML(
            Html::rawElement(
                'p',
                [],
                Html::element(
                    'a',
                    [
                        'class' => 'mw-ui-button mw-ui-progressive',
                        'href' => $this->getPageTitle()->getLocalURL( [ 'start' => 1 ] ),
                    ],
                    $this->msg( 'secureuniversityauth-login-button' )->text()
                )
            )
        );
    }
}
