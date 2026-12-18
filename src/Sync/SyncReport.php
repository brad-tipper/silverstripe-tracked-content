<?php

namespace BradTipper\TrackedContent\Sync;

/** What a sync did, per record (collection/key). */
final class SyncReport
{
    /** @var list<string> */
    public array $created = [];

    /** @var list<string> */
    public array $updated = [];

    /** @var list<string> */
    public array $unchanged = [];

    /** @var list<string> records no longer managed because their file was removed */
    public array $released = [];

    /** @var array<string, string> label => message */
    public array $errors = [];

    public function summary(): string
    {
        return sprintf(
            '%d created, %d updated, %d unchanged, %d released, %d failed',
            count($this->created),
            count($this->updated),
            count($this->unchanged),
            count($this->released),
            count($this->errors),
        );
    }
}
