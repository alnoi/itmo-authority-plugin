<?php

class SpecialUniversityAuthCallback extends SpecialPage {
    public function __construct() {
        parent::__construct( 'UniversityAuthCallback' );
    }

    public function execute( $par ) {
        $this->setHeaders();

        $status = SecureUniversityAuth::completeLogin( $this->getRequest(), $this->getContext() );
        if ( !$status->isOK() ) {
            $this->getOutput()->addHTML(
                Html::rawElement(
                    'div',
                    [ 'class' => 'errorbox' ],
                    htmlspecialchars( $status->getWikiText() )
                ) .
                Html::element( 'div', [ 'class' => 'visualClear' ], '' )
            );
            return;
        }

        $user = $status->value['user'];
        $this->getOutput()->wrapWikiMsg(
            "<div class=\"successbox\">\n$1\n</div><div class=\"visualClear\"></div>",
            [ 'secureuniversityauth-callback-success', $user->getName(), SecureUniversityAuth::getRoleLabel( $user ) ]
        );
        $this->getOutput()->returnToMain();
    }
}
