<?php

declare(strict_types=1);

namespace OctaVideo\Exception;

/**
 * Every exception this package throws implements it: `catch (OctaVideoException $e)` catches them all.
 */
interface OctaVideoException extends \Throwable
{
}
