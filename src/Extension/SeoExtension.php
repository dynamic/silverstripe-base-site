<?php

namespace Dynamic\Base\Extension;

use DNADesign\Elemental\Models\ElementalArea;
use DNADesign\Elemental\Models\ElementContent;
use Innoweb\SocialMeta\Extensions\SiteTreeExtension;
use SilverStripe\CMS\Model\VirtualPage;
use SilverStripe\Forms\FieldList;
use SilverStripe\Core\Extension;
use SilverStripe\Dev\Deprecation;
use SilverStripe\ORM\FieldType\DBField;

/**
 * Class SeoExtension
 *
 * @property SiteTree|SeoExtension $owner
 */
class SeoExtension extends Extension
{
    const META_CHAR_COUNT_MAX = 155;

    /**
     * @param FieldList $fields
     */
    public function updateCMSFields(FieldList $fields)
    {
        if (class_exists(SiteTreeExtension::class)) {
            if ($meta_title = $fields->dataFieldByName('MetaTitle')) {
                $meta_title->setTargetLength(45, 25, 60);
            }
        }

        if (!$this->owner instanceof VirtualPage ||
            in_array('MetaDescription', $this->owner->config()->get('non_virtual_fields'))) {
            if ($meta_description = $fields->dataFieldByName('MetaDescription')) {
                $meta_description->setTargetLength(130, 70, static::META_CHAR_COUNT_MAX);
            }
        }
    }

    public function updateMetaComponents(&$tags)
    {
        $metaLimit = $this->owner->config()->get('meta_description_character_limit')
            ?: static::META_CHAR_COUNT_MAX;

        // Not dbObject(): on a VirtualPage that reads the page's own stored copy, not the source page's value.
        $description = $this->owner->MetaDescription;

        /**
         * https://stackoverflow.com/a/35653771
         *
         * The check skips spaces and periods; LimitCharacters() counts every character.
         * preg_match_all() returns false on invalid UTF-8, which leaves the tag as core built it.
         */
        if ($description && preg_match_all('/[^ \.]/u', $description) > $metaLimit) {
            $tags['description'] = [
                'attributes' => [
                    'name' => 'description',
                    'content' => DBField::create_field('Text', $description)->LimitCharacters($metaLimit),
                ],
            ];
        }
    }

    /**
     * The SearchContent field this listed was removed in 8.1.0, so this returns an empty list.
     *
     * @return array
     *
     * @deprecated 8.1.0 Will be removed without equivalent functionality to replace it in a future major release.
     */
    public function seoContentFields()
    {
        Deprecation::notice(
            '8.1.0',
            'SeoExtension::seoContentFields() is deprecated and returns an empty list: the SearchContent field was'
            . ' removed. It will be removed without equivalent functionality in a future major release.',
            Deprecation::SCOPE_GLOBAL
        );

        return [];
    }

    /**
     * @return string|void
     *
     * @deprecated 8.1.0 Will be removed without equivalent functionality to replace it in a future major release.
     */
    protected function generateElementPreview()
    {
        Deprecation::notice(
            '8.1.0',
            'SeoExtension::generateElementPreview() is deprecated. It will be removed without equivalent'
            . ' functionality in a future major release.',
            Deprecation::SCOPE_GLOBAL
        );

        if ($this->owner->hasMethod('getElementsForSearch')) {
            return
                ltrim(
                    rtrim(
                        preg_replace("/\r|\n|\s+/", " ", $this->owner->getElementsForSearch())
                    )
                );
        }
    }

    /**
     * @return null
     *
     * @deprecated deprecated since version 4.0.9
     */
    protected function generateMetaDescription()
    {
        if ($this->owner->hasMethod('ElementalArea')) {
            /** @var ElementalArea $area */
            if ($area = $this->owner->ElementalArea()) {
                if ($content = $area->Elements()->filter('ClassName', ElementContent::class)->first()) {
                    return $content->dbObject('HTML')->LimitCharacters(150);
                }
            }
        }

        if ($this->owner->Content) {
            return $this->owner->dbObject('Content')->LimitCharacters(150);
        }

        return null;
    }
}
