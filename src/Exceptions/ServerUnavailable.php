<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Exceptions;

/** Centrifugo no respondió a tiempo o rechazó la llamada. El mensaje nunca lleva tickets ni datos de usuario. */
final class ServerUnavailable extends \RuntimeException
{
}
