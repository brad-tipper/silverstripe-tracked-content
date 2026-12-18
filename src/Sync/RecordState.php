<?php

namespace BradTipper\TrackedContent\Sync;

use SilverStripe\Core\ClassInfo;
use SilverStripe\ORM\DataObject;

/**
 * Which records came from which file. Kept in its own table so any DataObject can be managed without extra columns.
 *
 * @property string $Collection
 * @property string $RecordKey
 * @property string $RecordClass
 * @property int $RecordID
 * @property string $Source
 * @property string $Hash
 * @property string $LockedFields comma separated field names set by the file
 */
class RecordState extends DataObject
{
    private static $table_name = 'TrackedContent_RecordState';

    private static $db = [
        'Collection' => 'Varchar(100)',
        'RecordKey' => 'Varchar(255)',
        'RecordClass' => 'Varchar(255)',
        'RecordID' => 'Int',
        'Source' => 'Varchar(255)',
        'Hash' => 'Varchar(40)',
        'LockedFields' => 'Text',
    ];

    private static $indexes = [
        'RecordKey' => true,
        'RecordID' => true,
    ];

    public static function forKey(string $collection, string $key): ?self
    {
        return self::get()->setUseCache(false)->filter(['Collection' => $collection, 'RecordKey' => $key])->first();
    }

    public static function forRecord(DataObject $record): ?self
    {
        if (!$record->isInDB()) {
            return null;
        }
        return self::get()->filter([
            'RecordID' => $record->ID,
            'RecordClass' => array_values(ClassInfo::ancestry($record, false)),
        ])->first();
    }

    /** The record this state points at, if it still exists. */
    public function record(): ?DataObject
    {
        $class = $this->RecordClass;
        if (!$class || !class_exists($class)) {
            return null;
        }
        return DataObject::get($class)->setUseCache(false)->byID($this->RecordID);
    }
}
