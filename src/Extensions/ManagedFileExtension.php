<?php

namespace BradTipper\TrackedContent\Extensions;

use BradTipper\TrackedContent\TrackedContent;
use SilverStripe\Assets\File;
use SilverStripe\Assets\Folder;
use SilverStripe\Core\Extension;
use SilverStripe\Security\Member;

/**
 * Files (and folders) imported from the content directory are read-only in the CMS while the committed file exists.
 * Once it is gone from the repository the imported copy can be deleted.
 *
 * @property string|null $ManagedPath path relative to the content assets directory
 * @property string|null $ManagedHash sha1 of the committed file at import
 * @extends Extension<File>
 */
class ManagedFileExtension extends Extension
{
    private static array $db = [
        'ManagedPath' => 'Varchar(255)',
        'ManagedHash' => 'Varchar(40)',
    ];

    private static array $indexes = [
        'ManagedPath' => true,
    ];

    public function canEdit(?Member $member = null): ?bool
    {
        return $this->hasSource($member) ? false : null;
    }

    public function canDelete(?Member $member = null): ?bool
    {
        return $this->hasSource($member) ? false : null;
    }

    /** Whether the committed file (or, for a folder, anything inside it) is still in the repository. */
    private function hasSource(?Member $member): bool
    {
        $path = (string) $this->owner->ManagedPath;
        if ($path === '') {
            return false;
        }
        if ($this->owner instanceof Folder) {
            foreach (File::get()->filter('ParentID', $this->owner->ID) as $child) {
                if ($child->canDelete($member) === false) {
                    return true;
                }
            }
            return false;
        }
        return is_file(TrackedContent::contentDir() . '/' . $path) || is_file(TrackedContent::assetsDir() . '/' . $path);
    }
}
