<?php

namespace Dynamic\Base\Extension;

use Innoweb\SocialMeta\Extensions\SiteTreeExtension;
use SilverStripe\CMS\Model\VirtualPage;
use SilverStripe\Forms\FieldList;
use SilverStripe\Core\Extension;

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

    public function MetaComponents(&$tags)
    {
        $metaLimit = $this->owner->config()->get('meta_description_character_limit')
            ?: static::META_CHAR_COUNT_MAX;

        /**
         * https://stackoverflow.com/a/35653771
         */
        if ($this->owner->MetaDescription && preg_match_all('/[^ \.]/', $this->owner->MetaDescription) > $metaLimit) {
            $tags['description'] = [
                'attributes' => [
                    'name' => 'description',
                    'content' => $this->owner->dbObject('MetaDescription')->LimitCharacters($metaLimit),
                ],
            ];
        }
    }
}
