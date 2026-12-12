# Silverstripe Base Site

Base page types and extensions for SilverStripe websites

[![CI](https://github.com/dynamic/silverstripe-base-site/actions/workflows/ci.yml/badge.svg)](https://github.com/dynamic/silverstripe-base-site/actions/workflows/ci.yml) [![Sponsors](https://img.shields.io/badge/GitHub-Sponsors-ff69b4?logo=github)](https://github.com/sponsors/dynamic)

[![Latest Stable Version](https://poser.pugx.org/dynamic/silverstripe-base-site/v/stable)](https://packagist.org/packages/dynamic/silverstripe-base-site)
[![Total Downloads](https://poser.pugx.org/dynamic/silverstripe-base-site/downloads)](https://packagist.org/packages/dynamic/silverstripe-base-site)
[![Latest Unstable Version](https://poser.pugx.org/dynamic/silverstripe-base-site/v/unstable)](https://packagist.org/packages/dynamic/silverstripe-base-site)
[![License](https://poser.pugx.org/dynamic/silverstripe-base-site/license)](https://packagist.org/packages/dynamic/silverstripe-base-site)

## Requirements

* PHP: ^8.3
* axllent/silverstripe-email-obfuscator: ^2
* dnadesign/silverstripe-elemental: ^6
* dynamic/silverstripe-site-tools: ^7
* jonom/silverstripe-betternavigator: ^7
* jonom/silverstripe-text-target-length: ^2
* silverstripe/linkfield: ^5.0
* silverstripe/recipe-cms: ^6
* silverstripe/sharedraftcontent: ^4
* symbiote/silverstripe-gridfieldextensions: ^5
* tractorcow/silverstripe-robots: ^5
* unclecheese/display-logic: ^4
* wilr/silverstripe-googlesitemaps: ^4

## Installation

`composer require dynamic/silverstripe-base-site`

## Features

- **Multiple Page Types**: HomePage, BlockPage, CampaignLandingPage, SearchPage
- **Header Image Support**: Add hero images to pages
- **Elemental Integration**: Full page builder support with drag-and-drop elements
- **Shared Drafts**: Collaborate with shared draft content management
- **SEO Tools**: Google Sitemaps, robots.txt configuration, and configurable meta title/description length targets
- **Site Branding & Navigation**: `SiteConfig`-level logo (with retina variant) or title/slogan toggle, footer navigation columns and link groups, social links, and utility links
- **CMS Field Organization**: Reorders CMS fields for a more logical editing experience
- **Better Navigation**: Enhanced CMS navigation via jonom/betternavigator
- **Email Obfuscation**: Protected email links from spam bots

## Configuration

- `Dynamic\Base\Model\SocialLink.social_channels` / `.social_icons` / `.default_icon` — the supported social platforms and their Bootstrap Icons mapping (see `_config/social-channels.yml`)

## Documentation

- [Recommended configuration](docs/en/index.md)
- [Social Links](docs/SocialLinks.md)

## Upgrading

### Requires `dynamic/silverstripe-site-tools` `^7`

9.0.0 requires site-tools `^7`, which no longer installs with site-tools 6.x. Site-tools 7
removes the classes deprecated in its 6.1.0 release, and the two composer requirements that
went with them:

- `Dynamic\SiteTools\Extension\ElementListLayoutExtension`
- `Dynamic\SiteTools\Extension\PrevNextExtension`
- `Dynamic\SiteTools\Traits\OutputTrait`
- `Dynamic\SiteTools\Traits\YieldTrait`
- `unclecheese/display-logic`
- `symbiote/silverstripe-gridfieldextensions`

Base-site uses two of those packages itself, so 9.0.0 requires them directly instead of
relying on site-tools to bring them in:

- `unclecheese/display-logic` - `TemplateDataExtension` hides the logo `UploadField`s with
  `hideUnless()`.
- `symbiote/silverstripe-gridfieldextensions` - `TemplateDataExtension`, `NavigationColumn`
  and `NavigationGroup` use `GridFieldOrderableRows`, and `NavigationGroup` also uses
  `GridFieldAddExistingSearchButton`. It also arrives through
  `dnadesign/silverstripe-elemental`, which base-site requires.

Sites that referenced any of the removed site-tools classes must drop those references when
they move to site-tools 7.

### `SearchContent` is gone from `SeoExtension`

`SeoExtension` no longer declares a `SearchContent` field or a `SearchFields` fulltext
index over it, and no longer hooks `onBeforeWrite()`. Sites whose custom code queried
`SearchContent` directly (templates printing `$SearchContent`, ORM filters on that field,
or custom `MATCH` queries) will stop seeing that data after this change.

`dev/build` neither drops columns nor removes indexes that a class stops declaring, so
existing installs keep the stale, frozen data behind - including the storage cost of a large
`HTMLText` column on every row of `SiteTree_Versions`. To drop it by hand after deploying:

```sql
ALTER TABLE SiteTree DROP COLUMN SearchContent;
ALTER TABLE SiteTree_Live DROP COLUMN SearchContent;
ALTER TABLE SiteTree_Versions DROP COLUMN SearchContent;
```

Dropping the column also removes it from any index that contains it. Sites without
`FulltextSearchable` lose the old `SearchFields` index entirely. Sites with it keep core's
`SearchFields` index on `Title, MenuTitle, Content, MetaDescription`, which `dev/build`
already manages. Don't drop that index by hand.

Skip any statement for a table that has no such column - for example a site that
never ran an older version of this module. On a large site, altering `SiteTree_Versions`
can rebuild the whole table, so take a backup and run it in a maintenance window.

This removal breaks public API for anyone still using it: templates printing
`$SearchContent` and ORM filters on that field stop working.
9.0.0 removes `SeoExtension::seoContentFields()` and `generateElementPreview()`
(deprecated in 8.1.0) and the unused `generateMetaDescription()`, with no replacement.

## Maintainers

 *  [Dynamic](https://www.dynamicagency.com) (<dev@dynamicagency.com>)

## Bugtracker

Bugs are tracked in the issues section of this repository. Before submitting an issue please read over existing issues to ensure yours is unique.

If the issue does look like a new bug:

 - Create a new issue
 - Describe the steps required to reproduce your issue, and the expected outcome. Unit tests, screenshots and screencasts can help here.
 - Describe your environment as detailed as possible: SilverStripe version, Browser, PHP version, Operating System, any installed SilverStripe modules.

Please report security issues to the module maintainers directly. Please don't file security issues in the bugtracker.

## Development and contribution

If you would like to make contributions to the module please ensure you raise a pull request and discuss with the module maintainers.

## License

See [License](LICENSE.md)
