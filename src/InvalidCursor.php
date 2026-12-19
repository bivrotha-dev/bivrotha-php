<?php

declare(strict_types=1);

namespace Bivrotha;

/** 400 whose fields carry rule invalid_cursor ($errorCode 'invalid_cursor'): pass nextCursor back unchanged, same sort. */
final class InvalidCursor extends BivrothaException
{
}
