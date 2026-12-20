# silverstripe-base-site

Base page types for SilverStripe websites

Also see [dynamic/recipe-silverstripe-base-site](https://github.com/dynamic/recipe-silverstripe-base-site):

## Recommended configuration

```
---
name: base-site-config
After:
  - '*'
---
SilverStripe\SiteConfig\SiteConfig:
  extensions:
    - Dynamic\Base\Extension\TemplateDataExtension
    - Dynamic\SiteTools\Extension\ReviewContentDataExtension

SilverStripe\CMS\Model\SiteTree:
  extensions:
    - Dynamic\Base\Extension\CmsDesignDataExtension
    - Dynamic\Base\Extension\SeoExtension

Dynamic\Base\Page\HomePage:
  extensions:
    - Dynamic\SiteTools\Extension\HeaderImageExtension
    - DNADesign\Elemental\Extensions\ElementalPageExtension

Dynamic\Base\Page\BlockPage:
  extensions:
    - Dynamic\SiteTools\Extension\HeaderImageExtension
    - DNADesign\Elemental\Extensions\ElementalPageExtension

Dynamic\Base\Page\CampaignLandingPage:
  extensions:
    - Dynamic\SiteTools\Extension\HeaderImageExtension
    - DNADesign\Elemental\Extensions\ElementalPageExtension

SilverStripe\Blog\Model\BlogPost:
  extensions:
    - DNADesign\Elemental\Extensions\ElementalPageExtension
    - Dynamic\SiteTools\Extension\PreviewExtension
    - Dynamic\SiteTools\Extension\BlogPostDataExtension

SilverStripe\UserForms\Model\EditableFormField:
  extensions:
    - Dynamic\SiteTools\Extension\DataobjectPermissionExtension

SilverStripe\UserForms\Model\EditableCustomRule:
  extensions:
    - Dynamic\SiteTools\Extension\DataobjectPermissionExtension
```

## Site Search

Base site ships `Dynamic\Base\Page\SearchPage`, a page type that renders search results using SilverStripe core's built-in `SearchForm()`. Create a `SearchPage` in the CMS to add a search results page to your site.

## Footer navigation

Footer navigation is a two-level chain: `SiteConfig` has many `NavigationColumn`s, each of
which has many `NavigationGroup`s, and each group owns its `NavigationLinks`
(`silverstripe/linkfield` `Link` records, which are versioned). `SiteConfig` owns its columns and
each column owns its groups, so `publishRecursive()` on `SiteConfig` or on a column reaches every
footer link beneath it (in the Draft reading mode; in the default Live mode a draft-only link is not
found).

Permissions on footer links are open. `NavigationGroup::canEdit()` returns `true` for every member,
including none, and a `linkfield` `Link` resolves `canPublish()` through `canEdit()` to its owner -
so any member who gets a save of the group to happen takes that group's draft links live, and
nothing between the link edit and the publish asks who authored the edit. Restricting that means
overriding `NavigationGroup::canEdit()` in a descendant class: the publish check is made on the
`Link`, so a `canPublish()` on `NavigationGroup` is never consulted, and `canEdit()` returns `true`
without consulting `extendedCan()`, so an Extension cannot override it either. Requiring a specific
permission there is tracked as dynamic/silverstripe-base-site#211. The control that matters today is
that the footer GridField sits under Site Settings.

That override restricts the paths that ask the link, not every path that publishes it. A Site
Settings save or a column save runs core's `publishRecursive()` down the `$owns` chain, which never
calls `canPublish()`, so it publishes the draft links of every group beneath it, including groups
the saving member cannot edit. With a restricted subclass, an editor who can edit Site Settings but
not a given group still takes that group's draft links live by saving Settings for any reason. As
shipped this grants nothing new: `NavigationGroup::canEdit()` returns `true` for everyone, and the
logos, social links and utility links already publish the same way on a Settings save (see
[Publishing on save](#publishing-on-save)). A project that restricts groups and needs the
restriction to hold on those saves must also keep the cascade from reaching its groups, i.e. drop
the `NavigationColumns` or `NavigationGroups` ownership described above, which returns modal-only
link edits to needing a group save.

Site-owned links are different - `SocialLink`s and the logos sit under `SiteConfig`, whose
permissions are restrictive, so there the gate in
`Dynamic\Base\Traits\PublishesOwnedRecords::publishOwnedRecord()` genuinely denies and logs
"Skipped publishing ... left in draft" on a write from code. A CMS save publishes them regardless;
see [Publishing on save](#publishing-on-save) and [SocialLinks.md](../SocialLinks.md).

`NavigationGroup` is not versioned. After a save from the footer GridField detail form, core calls
`publishRecursive()` on the group, which cascades through its `$owns` declaration without a
`canPublish()` check (see [Publishing on save](#publishing-on-save)). On every write, including a
`write()` outside the CMS such as a BuildTask or deploy script,
`Dynamic\Base\Traits\PublishesOwnedRecords` publishes each owned link itself and checks
`canPublish()` for each one.

Links handled through the link modal go live on the next save of Site Settings, of the column
or of the group. `LinkFieldController::save()` writes the `Link` and then writes the owner only
when the owner relation is a `has_one`, and reordering (`linkSort()`) writes the `Link` alone, so
for the `has_many` `NavigationLinks` relation nothing saves the group at that moment, and the link
stays in draft until one of those saves. A Settings save or a column detail-form save reaches it
through core's `publishRecursive()` walk down the `$owns` chain; a group save reaches it through
the group's own hook as well. A `write()` on `SiteConfig` or on a column from code does not: the
trait publishes one level of `$owns` and skips the unversioned columns, and a column has no write
hook.

A link to a page publishes the link, not its target. `Page` is not in `SiteTreeLink`'s `$owns`, so
publishing a `SiteTreeLink` does not publish its `Page`. That is deliberate; linking to a page should
not publish it.

A link does publish whatever its `$owns` includes. As `linkfield` ships them, links own nothing but
the `FileTracking` entry every `DataObject` inherits, which is empty for a link. Config can add to
that: where `Dynamic\Essentials\Extension\LinkExtension` (`dynamic/silverstripe-essentials-tools`) is
applied to `Link`, every link type owns its `Icon`. An owned record goes live with its link when the
link itself has draft changes, which includes choosing a different icon. When only the owned record
has changed (the same icon file edited in Files, for example), a write from code skips the unmodified
link and leaves that record in draft; a CMS save publishes it, because core's `publishRecursive()`
walks the whole `$owns` chain.

A `FileLink` publishes its `File` only when `FileLink.owns` includes `File`. Essentials sites get
this from `dynamic/silverstripe-elemental-links`. A base-site install without that module does not,
so publish the file first there (or own it from a page that is published) before saving the group.
Otherwise a file that Asset Admin holds in draft, added to a group and saved, leaves the `FileLink`
live while the `File` stays in draft, so on the live site `FileLink::getURL()` finds no file and
renders that footer entry with an empty `href`, with nothing logged.

A `NavigationColumn` owns its `NavigationGroups`. It has no publish hook of its own: it does not
use the trait and declares no write hook, so a `write()` on a column from code publishes nothing.
A CMS save of a column does publish its groups' links, because every `DataObject` gets
`VersionedGridFieldItemRequest`, whose `saveFormIntoRecord()` calls `publishRecursive()` on a
record that is not versioned.

A publish failure on one link - any `\Exception` raised while publishing it, e.g. a validation
failure - is logged and blocks neither the group's save nor its sibling links; check the logs if
a footer link doesn't go live as expected.

A genuine PHP `\Error` is deliberately *not* caught. It escapes `write()`, so the request
surfaces as an error with `write()`'s own closing steps skipped, and the remaining links in that
save stay in draft. What is left behind depends on which branch `write()` took:

- **A column of the group changed.** The group row is committed, and because `onAfterWrite()`
  runs before `write()` clears its change tracking and cache, the in-memory group still reports
  itself dirty and cached lookups are stale for the rest of the request.
- **No column of the group changed** (links were edited directly, so `write()` took its
  no-changes branch). There was no row to commit and the group was never marked dirty, so only
  its cache is left unflushed.

That is intentional: an `\Error` is a bug in the process, not a data condition to log and carry
on from.

## What a Site Settings save publishes

Saving Site Settings publishes every record the `SiteConfig` owns, not just the fields on the
Settings form. `Dynamic\Base\Traits\PublishesOwnedRecords` walks `findOwned()`, the same traversal
core's `RecursivePublishableHandler` runs on every CMS save, so a save made through the CMS
publishes those relations whatever this module's trait does. On an Essentials install the effective
`$owns` holds 11 relations from five packages: `FileTracking` (`silverstripe/assets`'
`FileLinkTracking`, which is applied to every `DataObject`); `Logo`, `LogoRetina`, `UtilityLinks`
and `SocialLinks` (`dynamic/silverstripe-base-site`, this module); `LogoFooter`
(`dynamic/silverstripe-essentials-tools`); `DefaultSharingImage`
(`innoweb/silverstripe-social-share`); and `MicroDataSiteLogo`, `SocialMetaSiteImage`,
`MicroDataAdditionalLocations`, `MicroDataOpeningHours` (`innoweb/silverstripe-social-metadata`).
A file an editor embedded in a Settings HTML field through a shortcode therefore goes live with the
next Settings save (`FileTracking` is filled from shortcode usage), and so does a draft footer logo,
sharing image or schema image, not only the four relations this module declares.
`testFileTrackingFilesPublishOnSiteConfigWrite()` pins the `FileTracking` relation itself - this
module adds no HTML field to `SiteConfig`, so the test attaches the file to the relation directly -
and `testDraftEditOfAPublishedLogoGoesLiveOnSiteConfigWrite()` pins the edited-logo case. Both are in
`tests/Extension/TemplateDataExtensionTest.php`.

On Silverstripe CMS 6.3+, Files > Edit image saves the edited logo as a draft of the same file. The next Settings save publishes it. Publish or revert the edit in Files before saving Settings if it is not ready.

## Publishing on save

`SiteConfig`, `NavigationColumn` and `NavigationGroup` are not versioned, so the records they own
(social and utility links, logos, footer links) are published for them when they are saved. Two
things do that.

- **Core, on a CMS save.** `silverstripe/versioned` publishes an unversioned record's owned records
  after the CMS saves it, with no `canPublish()` check. A save from an admin section, Site Settings
  included (`SiteConfigLeftAndMain` extends `SingleRecordAdmin`), runs
  `RecursivePublishableHandler::onAfterSave()`, which `versioned` attaches to every `LeftAndMain`. A
  save from a GridField detail form, such as a footer `NavigationGroup`, runs
  `VersionedGridFieldItemRequest::saveFormIntoRecord()`, which `VersionedGridFieldDetailForm` uses for
  every `RecursivePublishable` record whose class does not set `versioned_gridfield_extensions: false`
  and whose GridField sets no item request class of its own.
  Both call `publishRecursive()` on the saved record.
- **This module, on every write.** `Dynamic\Base\Traits\PublishesOwnedRecords` publishes from the
  write hooks of `SiteConfig` and `NavigationGroup`, so a write from code (a BuildTask, a deploy
  script) publishes too. It publishes the versioned records each one owns directly, so it does not
  reach footer links from `SiteConfig`, and `NavigationColumn` has no such hook. It checks
  `canPublish()` on each record and leaves a denied record in draft with a "Skipped publishing ... left
  in draft" warning.

The trait's permission check therefore governs writes from code only. On a CMS save core publishes
after the write, so a record the trait denied goes live anyway: a member who can edit Site Settings
but cannot publish the chosen logo file still takes the logo live, and the log still holds the trait's
"Skipped publishing" line for it. This is the framework's intended behaviour: through the CMS, the
right to edit an unversioned owner is the right to publish what it owns.
`testCmsSavePublishesOwnedRecordsRegardlessOfCanPublish()` in
`tests/Extension/TemplateDataExtensionTest.php` pins it.

The same publish takes the Files behind footer and utility `FileLink`s live with their links wherever
`FileLink.owns` includes `File`. Essentials sites get that config from
`dynamic/silverstripe-elemental-links`.
