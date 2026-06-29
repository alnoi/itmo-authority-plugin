<?php

class SecureUniversityAuthHooks {
    public static function onBeforePageDisplay( OutputPage &$out, Skin &$skin ) {
        $user = RequestContext::getMain()->getUser();
        $loginUrl = SpecialPage::getTitleFor( 'UniversityLogin' )->getLocalURL();
        $rolesUrl = SpecialPage::getTitleFor( 'UniversityRoles' )->getLocalURL();
        $suggestionsUrl = SpecialPage::getTitleFor( 'UniversitySuggestions' )->getLocalURL();

        $out->addHTML(
            '<div style="padding: 8px; background: #eef; border: 1px solid #99c; margin-bottom: 10px;">' .
            '<strong>SecureUniversityAuth</strong>: ' .
            htmlspecialchars( SecureUniversityAuth::getRoleLabel( $user ) ) .
            ' | <a href="' . htmlspecialchars( $loginUrl ) . '">вход через MyITMO</a>' .
            ' | <a href="' . htmlspecialchars( $suggestionsUrl ) . '">предложить правку</a>' .
            ' | <a href="' . htmlspecialchars( $rolesUrl ) . '">роли</a>' .
            '</div>'
        );

        return true;
    }

    public static function onGetUserPermissionsErrors( &$title, &$user, $action, &$result ) {
        if ( $action !== 'edit' && $action !== 'create' ) {
            return true;
        }

        if ( SecureUniversityAuth::userCanEditTitle( $user, $title ) ) {
            return true;
        }

        if ( in_array( 'teacher', $user->getGroups(), true ) || in_array( 'editor', $user->getGroups(), true ) ) {
            $result = [ 'secureuniversityauth-section-access-denied', $title->getPrefixedText() ];
            return false;
        }

        return true;
    }
}
