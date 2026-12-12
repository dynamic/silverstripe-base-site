<?php

namespace Dynamic\Base\Model;

use SilverStripe\Core\Validation\ValidationResult;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\GridField\GridField;
use SilverStripe\Forms\GridField\GridFieldAddExistingAutocompleter;
use SilverStripe\Forms\GridField\GridFieldConfig_RecordEditor;
use SilverStripe\Forms\GridField\GridFieldDeleteAction;
use SilverStripe\Forms\HeaderField;
use SilverStripe\Forms\LiteralField;
use SilverStripe\ORM\DataObject;
use SilverStripe\SiteConfig\SiteConfig;
use Symbiote\GridFieldExtensions\GridFieldOrderableRows;

/**
 * Class NavigationColumn.
 *
 * @property string $Title
 * @property int $SortOrder
 * @property int $ConfigID
 * @method DataList|NavigationGroup[] NavigationGroups()
 */
class NavigationColumn extends DataObject
{
    /**
     * @var string
     */
    private static $singular_name = 'Column';

    /**
     * @var string
     */
    private static $plural_name = 'Columns';

    /**
     * @var string
     */
    private static $table_name = 'NavigationColumn';

    /**
     * @var array
     */
    private static $db = array(
        'Title' => 'Varchar(255)',
        'SortOrder' => 'Int',
    );

    /**
     * @var array
     */
    private static $has_one = array(
        'Config' => SiteConfig::class,
    );

    /**
     * @var array
     */
    private static $has_many = array(
        'NavigationGroups' => NavigationGroup::class,
    );

    /**
     * Owning its groups lets publishRecursive() on the column, or on a SiteConfig that owns its
     * columns, reach each group's NavigationLinks through NavigationGroup's own $owns.
     *
     * @var array
     */
    private static array $owns = [
        'NavigationGroups',
    ];

    /**
     * Pinned so owning NavigationGroups does not make duplicate() copy them: with this left empty,
     * RecursivePublishable::onBeforeDuplicate() falls back to the has_many/many_many entries of
     * $owns. FileTracking is what that fallback produced before the column owned its groups.
     *
     * @var array
     */
    private static array $cascade_duplicates = [
        'FileTracking',
    ];

    /**
     * Deleting a column deletes its groups; each group's onBeforeDelete() archives its links.
     *
     * @var array
     */
    private static array $cascade_deletes = [
        'NavigationGroups',
    ];

    /**
     * @var array
     */
    private static $summary_fields = [
        'Title' => 'Title',
        'GroupList' => 'Groups',
        'LinkList' => 'Links',
    ];

    /**
     * @var array
     */
    private static $searchable_fields = [
        'Title',
    ];

    /**
     * @return \SilverStripe\Forms\FieldList
     */
    public function getCMSFields()
    {
        $this->beforeUpdateCMSFields(function (FieldList $fields) {
            $fields->removeByName(array(
                'ConfigID',
                'SortOrder',
                'NavigationGroups',
            ));

            $fields->dataFieldByName('Title')
                ->setDescription('For internal reference only');

            // navigation groups
            if ($this->ID) {
                $config = GridFieldConfig_RecordEditor::create()
                    ->removeComponentsByType([
                        GridFieldAddExistingAutocompleter::class,
                        GridFieldDeleteAction::class,
                    ])->addComponents(
                        GridFieldOrderableRows::create('SortOrder'),
                        GridFieldDeleteAction::create(false)
                    );
                $footerLinks = GridField::create(
                    'NavigationGroups',
                    'Link Groups',
                    $this->NavigationGroups()->sort('SortOrder'),
                    $config
                );

                $fields->addFieldsToTab('Root.Main', array(
                    $footerLinks
                        ->setDescription('Add a group of links to a column in the footer navigation area'),
                ));
            }
        });
        return parent::getCMSFields();
    }


    /**
     * @return string
     */
    public function GroupList()
    {
        $i = 0;

        if ($this->NavigationGroups()) {
            foreach ($this->NavigationGroups()->sort('SortOrder') as $link) {
                ++$i;
            }
        }

        return $i;
    }

    /**
     * @return string
     */
    public function LinkList()
    {
        $i = 0;

        if ($this->NavigationGroups()) {
            foreach ($this->NavigationGroups() as $group) {
                foreach ($group->NavigationLinks() as $link) {
                    ++$i;
                }
            }
        }

        return $i;
    }

    /**
     * @return ValidationResult
     */
    public function validate(): ValidationResult
    {
        $result = parent::validate();

        if (!$this->Title) {
            $result->addError('A Title is required before you can save');
        }

        return $result;
    }

    /**
     * Set permissions, allow all users to access by default.
     * Override in descendant classes, or use PermissionProvider.
     *
     * @param null $member
     * @param array $context
     *
     * @return bool
     */
    public function canCreate($member = null, $context = [])
    {
        return true;
    }

    /**
     * @param null $member
     *
     * @return bool
     */
    public function canView($member = null, $context = [])
    {
        return true;
    }

    /**
     * @param null $member
     *
     * @return bool
     */
    public function canEdit($member = null, $context = [])
    {
        return true;
    }

    /**
     * @param null $member
     *
     * @return bool
     */
    public function canDelete($member = null, $context = [])
    {
        return true;
    }
}
