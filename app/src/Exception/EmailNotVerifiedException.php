<?php

declare(strict_types=1);

namespace App\Exception;

use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;

/**
 * EmailNotVerifiedException — refus de connexion : l'adresse email du compte n'est
 * pas encore confirmée.
 *
 * Levée par UserChecker::checkPreAuth().
 *
 * POURQUOI une classe dédiée, plutôt que CustomUserMessageAccountStatusException ?
 *   La page de connexion doit reconnaître CE refus-là pour proposer, juste en
 *   dessous, un bouton « Recevoir un nouveau lien de confirmation ». Comparer le
 *   texte du message serait fragile : la moindre retouche du texte ferait
 *   disparaître le bouton. Tester la classe de l'exception est fiable :
 *   AuthController::login() fait `$error instanceof EmailNotVerifiedException`.
 *
 * POURQUOI hériter de CustomUserMessageAccountStatusException ?
 *   Par défaut, Symfony Security remplace le message des refus liés à l'état du
 *   compte par « Identifiants invalides », pour ne rien révéler. Cette classe-là
 *   fait exception : son message est fait pour être montré à l'utilisateur. En
 *   héritant, on garde l'affichage du message sur la page de connexion.
 *
 * Convention Symfony : une exception d'authentification est mise en session entre
 *   l'échec du POST /login et l'affichage de la page (redirection). Cette classe
 *   n'ajoute aucune propriété : la mise en session héritée de ses parentes suffit.
 */
final class EmailNotVerifiedException extends CustomUserMessageAccountStatusException
{
}
