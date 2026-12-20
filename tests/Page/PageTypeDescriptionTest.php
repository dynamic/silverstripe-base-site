<?php

namespace Dynamic\Base\Test\Page;

use Dynamic\Base\Page\BlockPage;
use Dynamic\Base\Page\CampaignLandingPage;
use Dynamic\Base\Page\HomePage;
use Dynamic\Base\Page\SearchPage;
use PHPUnit\Framework\Attributes\DataProvider;
use SilverStripe\Dev\SapphireTest;

/**
 * Every page type in this module must describe itself in the CMS "Add page" dialog,
 * which shows `i18n_classDescription()` (issue #241).
 */
class PageTypeDescriptionTest extends SapphireTest
{
    /**
     * @return array<string, array{class-string}>
     */
    public static function providePageTypes(): array
    {
        return [
            'BlockPage' => [BlockPage::class],
            'CampaignLandingPage' => [CampaignLandingPage::class],
            'HomePage' => [HomePage::class],
            'SearchPage' => [SearchPage::class],
        ];
    }

    /**
     * @param class-string $class
     */
    #[DataProvider('providePageTypes')]
    public function testPageTypeHasDescription(string $class): void
    {
        $this->assertNotEmpty(
            singleton($class)->i18n_classDescription(),
            "$class has a description for the Add page dialog"
        );
    }
}
