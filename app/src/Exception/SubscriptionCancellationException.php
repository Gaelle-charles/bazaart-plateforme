<?php

declare(strict_types=1);

namespace App\Exception;

/**
 * SubscriptionCancellationException — l'abonnement n'a pas pu être arrêté chez Stripe.
 *
 * Levée par AccountErasureService::stopSubscriptions() quand Stripe ne répond pas
 * ou refuse l'arrêt. La suppression du compte s'arrête alors AVANT toute
 * modification : sinon la personne, qui ne pourrait plus se connecter, continuerait
 * d'être prélevée sans pouvoir arrêter son abonnement.
 *
 * Le message est destiné au membre : RgpdController l'affiche tel quel.
 */
final class SubscriptionCancellationException extends \RuntimeException
{
    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct(
            'Votre compte n\'a pas été supprimé : nous n\'avons pas pu arrêter votre abonnement. '
            . 'Réessayez dans quelques minutes, ou écrivez-nous à bonjourbazaart@gmail.com.',
            0,
            $previous,
        );
    }
}
