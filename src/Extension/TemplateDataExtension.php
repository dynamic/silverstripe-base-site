<?php

namespace Dynamic\Base\Extension;

use Dynamic\Base\Model\NavigationColumn;
use Dynamic\Base\Model\SocialLink;
use Dynamic\Base\Traits\PublishesOwnedRecords;
use SilverStripe\AssetAdmin\Forms\UploadField;
use SilverStripe\Assets\Image;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\GridField\GridField;
use SilverStripe\Forms\GridField\GridFieldAddExistingAutocompleter;
use SilverStripe\Forms\GridField\GridFieldConfig_RecordEditor;
use SilverStripe\Forms\GridField\GridFieldDeleteAction;
use SilverStripe\Forms\OptionsetField;
use SilverStripe\LinkField\Form\MultiLinkField;
use SilverStripe\LinkField\Models\Link;
use SilverStripe\Core\Extension;
use SilverStripe\ORM\DataObject;
use Symbiote\GridFieldExtensions\GridFieldOrderableRows;

/**
 * Class \Dynamic\Base\Extension\TemplateDataExtension
 *
 * @property SiteConfig|TemplateDataExtension $owner
 * @property string $TitleLogo
 * @property int $LogoID
 * @property int $LogoRetinaID
 * @method Image Logo()
 * @method Image LogoRetina()
 * @method DataList|NavigationColumn[] NavigationColumns()
 * @method DataList|SocialLink[] SocialLinks()
 * @method DataList|Link[] UtilityLinks()
 */
class TemplateDataExtension extends Extension
{
    use PublishesOwnedRecords;

    /**
     * @var array
     */
    private static array $db = [
        'TitleLogo' => "Enum(array('Logo', 'Title'))",
    ];

    /**
     * @var array
     */
    private static array $has_one = [
        'Logo' => Image::class,
        'LogoRetina' => Image::class,
    ];

    /**
     * @var array
     */
    private static array $has_many = [
        'NavigationColumns' => NavigationColumn::class,
        'SocialLinks' => SocialLink::class . '.Owner',
        'UtilityLinks' => Link::class . '.Owner',
    ];

    /**
     * NavigationColumns is owned so publishRecursive() after a Site Settings save walks
     * SiteConfig > NavigationColumn > NavigationGroup > NavigationLinks and publishes a footer
     * link edited only in the link modal, which writes the Link alone.
     *
     * @var array
     */
    private static array $owns = [
        'Logo',
        'LogoRetina',
        'UtilityLinks',
        'SocialLinks',
        'NavigationColumns',
    ];

    /**
     * Pinned so owning NavigationColumns does not make duplicate() copy them: with this left
     * empty, RecursivePublishable::onBeforeDuplicate() falls back to the has_many/many_many
     * entries of $owns. These are what that fallback produced before SiteConfig owned its columns.
     *
     * @var array
     */
    private static array $cascade_duplicates = [
        'FileTracking',
        'SocialLinks',
        'UtilityLinks',
    ];

    /**
     * @var array
     */
    private static array $defaults = [
        'TitleLogo' => 'Title',
    ];

    /**
     * @param FieldList $fields
     * @return void
     */
    public function updateCMSFields(FieldList $fields): void
    {
        // options for logo or title display
        $logoOptions = [
            'Logo' => 'Display Logo',
            'Title' => 'Display Site Title and Slogan',
        ];

        $fields->addFieldsToTab('Root.Main', [
            $titlelogo = OptionsetField::create('TitleLogo', 'Branding', $logoOptions),
            $logo = UploadField::create('Logo', 'Logo'),
            $retinaLogo = UploadField::create('LogoRetina', 'Retina Logo'),
        ]);

        $logo->hideUnless($titlelogo->getName())->isEqualTo('Logo');
        $retinaLogo->hideUnless($titlelogo->getName())->isEqualTo('Logo');

        if ($this->getOwner()->ID) {
            $fields->addFieldsToTab('Root.Links.Utility', [
                MultiLinkField::create('UtilityLinks')
                    ->setTitle('Utility Links')
                    ->setDescription('Add links to the utility navigation area of your template'),
            ]);

            // footer navigation
            $config = GridFieldConfig_RecordEditor::create()->removeComponentsByType([
                GridFieldAddExistingAutocompleter::class,
                GridFieldDeleteAction::class,
            ])->addComponents(
                GridFieldOrderableRows::create('SortOrder'),
                GridFieldDeleteAction::create(false)
            );
            $footerLinks = GridField::create(
                'NavigationColumns',
                'Footer Navigation',
                $this->getOwner()->NavigationColumns()->sort('SortOrder'),
                $config
            );

            $fields->addFieldsToTab('Root.Links.Footer', [
                $footerLinks
                    ->setDescription('Add columns to the footer area of your template. After you create a column,
                        you\'ll be able to add groups of links to the footer navigation'),
            ]);
        }

        $fields->addFieldsToTab('Root.Links.Social', [
            MultiLinkField::create('SocialLinks')
                ->setDescription('Add links to your social media properties')
                ->setAllowedTypes([
                    SocialLink::class,
                ]),
        ]);
    }

    /**
     * SiteConfig itself isn't versioned, so the `$owns` ownership declaration above cascades a
     * publish to its owned records only when something calls publishRecursive() on it: core does
     * after a CMS save, nothing does for a write() from code. Publish them on every write so writes
     * from code (BuildTasks, deploy scripts) go live too.
     *
     * That write-time publish covers the Versioned records owned directly (Logo, LogoRetina,
     * SocialLinks, UtilityLinks). NavigationColumns are not versioned, so the trait skips them and
     * does not reach the footer links beneath them; only publishRecursive() walks that chain.
     *
     * @return void
     */
    public function onAfterWrite(): void
    {
        $this->publishOwnedRecords();
    }

    /**
     * The SiteConfig this extension is applied to - the record whose $owns declarations the
     * PublishesOwnedRecords trait traverses.
     *
     * Narrowed here because SilverStripe\Core\Extension::getOwner() is untyped, and the trait
     * calls findOwned(), validate() and reads ObsoleteClassName/ID off the result.
     *
     * @return DataObject
     */
    protected function getOwnedRecordsOwner(): DataObject
    {
        return $this->getOwner();
    }
}
