<?php

namespace App\Exceptions;

/**
 * Erreur OAuth (token absent, refresh impossible, mode « Testing » de
 * l'écran de consentement Google dont le refresh token expire en 7 jours).
 */
class L4OAuthException extends L4Exception {}
