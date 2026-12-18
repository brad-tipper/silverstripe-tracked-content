<?php

namespace BradTipper\TrackedContent\Extensions;

use BradTipper\TrackedContent\Sync\RecordState;
use DNADesign\Elemental\Models\BaseElement;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Core\ClassInfo;
use SilverStripe\Core\Convert;
use SilverStripe\Core\Extension;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\GridField\GridField;
use SilverStripe\Forms\GridField\GridFieldConfig_RecordViewer;
use SilverStripe\Forms\GridField\GridFieldDeleteAction;
use SilverStripe\Forms\GridField\GridFieldExportButton;
use SilverStripe\Forms\LiteralField;
use SilverStripe\ORM\DataObject;
use SilverStripe\Security\Member;

/**
 * Marks a record as configured from a content file: in the CMS, the fields the file sets are read-only and a notice
 * names the file. Applied to every page by this module; apply it to other classes in project config. Pages whose
 * file lists blocks also lose their block editor, and get a tab with the submissions of their form blocks so they
 * stay reachable. Records that are not pages cannot be deleted while their file exists.
 *
 * @extends Extension<DataObject>
 */
class ManagedRecordExtension extends Extension
{
    protected function updateCMSFields(FieldList $fields): void
    {
        $state = RecordState::forRecord($this->owner);
        if (!$state) {
            return;
        }
        // Another extension (Elemental's) may run after this one and add its fields back: run after all of them.
        $owner = $this->owner;
        $apply = function (FieldList $fields) use ($owner, $state): void {
            $this->lock($fields, $owner, $state);
        };
        (function () use ($apply) {
            $this->afterExtending('updateCMSFields', $apply);
        })->call($owner);
    }

    /** Visibility lives on the Settings tab, which is a separate form from the main fields. */
    protected function updateSettingsFields(FieldList $fields): void
    {
        $state = RecordState::forRecord($this->owner);
        if (!$state) {
            return;
        }
        foreach ($this->names($state) as $name) {
            $this->readonly($fields, $name);
        }
    }

    public function canDelete(?Member $member = null): ?bool
    {
        return $this->owner instanceof SiteTree || !RecordState::forRecord($this->owner) ? null : false;
    }

    public function canArchive(?Member $member = null): ?bool
    {
        return $this->owner instanceof SiteTree || !RecordState::forRecord($this->owner) ? null : false;
    }

    /** @return list<string> */
    private function names(RecordState $state): array
    {
        return array_values(array_filter(explode(',', (string) $state->LockedFields)));
    }

    private function lock(FieldList $fields, DataObject $owner, RecordState $state): void
    {
        $names = $this->names($state);
        $blocks = in_array('ElementalArea', $names, true);
        if ($blocks) {
            $fields->removeByName('ElementalArea');
            $fields->removeByName('Content');
        }
        foreach ($names as $name) {
            $this->readonly($fields, $name);
        }

        $source = Convert::raw2xml($state->Source);
        $what = $blocks ? "This page's content is" : 'This record is';
        $edit = $blocks ? ' URL and other settings below can still be edited.' : '';
        $notice = LiteralField::create(
            'ManagedRecordNotice',
            "<div class=\"alert alert-info\" role=\"status\"><strong>$what configured in code.</strong> "
            . "It comes from <code>$source</code> and is rebuilt on every deploy, so what it sets cannot be edited here. "
            . "Edit the file and deploy to change it.$edit</div>"
        );
        $fields->hasTabSet() ? $fields->findOrMakeTab('Root.Main')->unshift($notice) : $fields->unshift($notice);

        if ($blocks) {
            $submissions = $this->submissionsGrid($owner);
            if ($submissions) {
                $fields->addFieldToTab('Root.FormSubmissions', $submissions);
                $fields->findOrMakeTab('Root.FormSubmissions')->setTitle('Form submissions');
            }
        }
    }

    private function readonly(FieldList $fields, string $name): void
    {
        $field = $fields->dataFieldByName($name) ?? $fields->dataFieldByName($name . 'ID');
        if ($field) {
            $fields->replaceField($field->getName(), $field->performReadonlyTransformation());
        }
    }

    /** Submissions of every form block on this record, across all of them. */
    private function submissionsGrid(DataObject $owner): ?GridField
    {
        $formClass = 'DNADesign\\ElementalUserForms\\Model\\ElementForm';
        $submittedClass = 'SilverStripe\\UserForms\\Model\\Submission\\SubmittedForm';
        $areaId = (int) $owner->getField('ElementalAreaID');
        if (!class_exists($formClass) || !class_exists($submittedClass) || !$areaId) {
            return null;
        }
        $formIds = BaseElement::get()
            ->filter(['ParentID' => $areaId, 'ClassName' => ClassInfo::subclassesFor($formClass)])
            ->column('ID');
        if (!$formIds) {
            return null;
        }
        $config = GridFieldConfig_RecordViewer::create()
            ->addComponent(new GridFieldExportButton('buttons-before-left'))
            ->addComponent(new GridFieldDeleteAction());
        return GridField::create(
            'FormSubmissions',
            'Submissions',
            DataObject::get($submittedClass)->filter(['ParentID' => $formIds])->sort('Created', 'DESC'),
            $config
        );
    }
}
