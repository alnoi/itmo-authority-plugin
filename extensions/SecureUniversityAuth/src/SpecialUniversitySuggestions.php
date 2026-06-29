<?php

class SpecialUniversitySuggestions extends SpecialPage {
    const TOKEN_SALT = 'SecureUniversityAuthSuggestions';

    public function __construct() {
        parent::__construct( 'UniversitySuggestions' );
    }

    public function execute( $par ) {
        $this->setHeaders();

        if ( $this->getRequest()->wasPosted() ) {
            $this->handlePost();
        }

        $this->showCreateForm();
        $this->showSuggestions();
    }

    private function handlePost() {
        $request = $this->getRequest();
        if ( !$this->getUser()->matchEditToken( $request->getVal( 'token' ), self::TOKEN_SALT ) ) {
            $this->showStatus( Status::newFatal( 'secureuniversityauth-login-badtoken' ) );
            return;
        }

        $action = $request->getText( 'suggestion_action' );
        if ( $action === 'create' ) {
            $status = SecureUniversityAuth::createSuggestion(
                $this->getUser(),
                $request->getText( 'page' ),
                $request->getText( 'section' ),
                $request->getText( 'text' )
            );
            $this->showStatus( $status );
        } elseif ( $action === 'approve' || $action === 'reject' ) {
            $status = SecureUniversityAuth::reviewSuggestion(
                $this->getUser(),
                $request->getInt( 'suggestion_id' ),
                $action
            );
            $this->showStatus( $status );
        }
    }

    private function showCreateForm() {
        $token = $this->getUser()->getEditToken( self::TOKEN_SALT );
        $this->getOutput()->addWikiMsg( 'secureuniversityauth-suggestion-intro' );
        $this->getOutput()->addHTML(
            Html::openElement( 'form', [ 'method' => 'post' ] ) .
            Html::hidden( 'token', $token ) .
            Html::hidden( 'suggestion_action', 'create' ) .
            Html::rawElement(
                'p',
                [],
                Html::element( 'label', [], $this->msg( 'secureuniversityauth-suggestion-page' )->text() ) .
                '<br>' .
                Html::element( 'input', [ 'name' => 'page', 'required' => 'required', 'placeholder' => 'DiscreteMath/Intro' ] )
            ) .
            Html::rawElement(
                'p',
                [],
                Html::element( 'label', [], $this->msg( 'secureuniversityauth-suggestion-section' )->text() ) .
                '<br>' .
                Html::element( 'input', [ 'name' => 'section', 'required' => 'required', 'placeholder' => 'DiscreteMath' ] )
            ) .
            Html::rawElement(
                'p',
                [],
                Html::element( 'label', [], $this->msg( 'secureuniversityauth-suggestion-text' )->text() ) .
                '<br>' .
                Html::element( 'textarea', [ 'name' => 'text', 'required' => 'required', 'rows' => 8, 'cols' => 80 ], '' )
            ) .
            Html::rawElement(
                'p',
                [],
                Html::element(
                    'button',
                    [ 'type' => 'submit', 'class' => 'mw-ui-button mw-ui-progressive' ],
                    $this->msg( 'secureuniversityauth-suggestion-submit' )->text()
                )
            ) .
            Html::closeElement( 'form' )
        );
    }

    private function showSuggestions() {
        $store = SecureUniversityAuth::getSuggestionsForDisplay();
        $token = $this->getUser()->getEditToken( self::TOKEN_SALT );

        $this->getOutput()->addHTML( Html::element( 'h2', [], $this->msg( 'secureuniversityauth-suggestion-list' )->text() ) );
        if ( count( $store['items'] ) === 0 ) {
            $this->getOutput()->addHTML( Html::element( 'p', [], $this->msg( 'secureuniversityauth-suggestion-empty' )->text() ) );
            return;
        }

        $html = '';
        foreach ( array_reverse( $store['items'] ) as $item ) {
            $canReview = $item['status'] === 'pending' &&
                SecureUniversityAuth::userCanManageSection( $this->getUser(), $item['section'] );
            $actions = '';
            if ( $canReview ) {
                $actions =
                    Html::openElement( 'form', [ 'method' => 'post', 'style' => 'display:inline' ] ) .
                    Html::hidden( 'token', $token ) .
                    Html::hidden( 'suggestion_id', $item['id'] ) .
                    Html::element(
                        'button',
                        [ 'type' => 'submit', 'name' => 'suggestion_action', 'value' => 'approve' ],
                        $this->msg( 'secureuniversityauth-suggestion-approve' )->text()
                    ) .
                    ' ' .
                    Html::element(
                        'button',
                        [ 'type' => 'submit', 'name' => 'suggestion_action', 'value' => 'reject' ],
                        $this->msg( 'secureuniversityauth-suggestion-reject' )->text()
                    ) .
                    Html::closeElement( 'form' );
            }

            $html .= Html::rawElement(
                'div',
                [ 'style' => 'border:1px solid #ccc;margin:12px 0;padding:10px' ],
                Html::element(
                    'strong',
                    [],
                    '#' . $item['id'] . ' ' . $item['page'] . ' / ' . $item['section'] .
                        ' / ' . $item['status']
                ) .
                Html::element( 'p', [], 'Автор: ' . $item['author'] ) .
                Html::rawElement( 'pre', [], htmlspecialchars( $item['text'] ) ) .
                $actions
            );
        }

        $this->getOutput()->addHTML( $html );
    }

    private function showStatus( Status $status ) {
        if ( $status->isOK() ) {
            $this->getOutput()->wrapWikiMsg(
                "<div class=\"successbox\">\n$1\n</div><div class=\"visualClear\"></div>",
                'secureuniversityauth-suggestion-saved'
            );
        } else {
            $this->getOutput()->addHTML(
                Html::rawElement( 'div', [ 'class' => 'errorbox' ], htmlspecialchars( $status->getWikiText() ) ) .
                Html::element( 'div', [ 'class' => 'visualClear' ], '' )
            );
        }
    }
}
