<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Exceptions;

/** El tenant o el usuario tiene caracteres que harían ambiguo su id. */
final class InvalidIdentity extends \InvalidArgumentException
{
}
