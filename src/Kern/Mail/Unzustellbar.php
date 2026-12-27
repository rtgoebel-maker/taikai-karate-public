<?php

declare(strict_types=1);

namespace Wettkampf\Kern\Mail;

/** Der Mailserver meldet endgültig: Diese Adresse gibt es nicht. Ein weiterer Versuch ist zwecklos. */
final class Unzustellbar extends \RuntimeException {}
