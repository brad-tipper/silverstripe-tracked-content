<?php

namespace BradTipper\TrackedContent;

/** A problem in a content file or a sync that would lose data. The message names the file and path. */
class ContentException extends \RuntimeException
{
}
