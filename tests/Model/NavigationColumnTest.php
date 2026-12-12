<?php

namespace Dynamic\Base\Test\Model;

use Dynamic\Base\Model\NavigationColumn;
use Dynamic\Base\Model\NavigationGroup;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\LinkField\Models\ExternalLink;
use SilverStripe\LinkField\Models\Link;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Core\Validation\ValidationException;
use SilverStripe\Forms\FieldList;
use SilverStripe\Security\Member;
use SilverStripe\Versioned\Versioned;

/**
 * Class NavigationColumnTest.
 */
class NavigationColumnTest extends SapphireTest
{
    /**
     * @var string
     */
    protected static $fixture_file = '../fixtures.yml';

    /**
     *
     */
    public function testGetCMSFields()
    {
        $object = Injector::inst()->create(NavigationColumn::class);
        $fields = $object->getCMSFields();

        $this->assertInstanceOf(FieldList::class, $fields);
        $this->assertNull($fields->dataFieldByName('NavigationLinks'));

        $object = $this->objFromFixture(NavigationColumn::class, 'one');
        $fields = $object->getCMSFields();

        $this->assertInstanceOf(FieldList::class, $fields);
        $this->assertNotNull($fields->dataFieldByName('NavigationGroups'));
    }

    /**
     *
     */
    public function testValidateTitle()
    {
        $object = $this->objFromFixture(NavigationColumn::class, 'one');
        $object->Title = '';
        $this->expectException(ValidationException::class);
        $object->write();
    }

    /**
     *
     */
    public function testCanView()
    {
        $object = $this->objFromFixture(NavigationColumn::class, 'one');

        $admin = $this->objFromFixture(Member::class, 'admin');
        $this->assertTrue($object->canView($admin));

        $member = $this->objFromFixture(Member::class, 'default');
        $this->assertTrue($object->canView($member));
    }

    /**
     *
     */
    public function testCanEdit()
    {
        $object = $this->objFromFixture(NavigationColumn::class, 'one');

        $admin = $this->objFromFixture(Member::class, 'admin');
        $this->assertTrue($object->canEdit($admin));

        $member = $this->objFromFixture(Member::class, 'default');
        $this->assertTrue($object->canEdit($member));
    }

    /**
     *
     */
    public function testCanDelete()
    {
        $object = $this->objFromFixture(NavigationColumn::class, 'one');

        $admin = $this->objFromFixture(Member::class, 'admin');
        $this->assertTrue($object->canDelete($admin));

        $member = $this->objFromFixture(Member::class, 'default');
        $this->assertTrue($object->canDelete($member));
    }

    /**
     *
     */
    public function testCanCreate()
    {
        $object = $this->objFromFixture(NavigationColumn::class, 'one');

        $admin = $this->objFromFixture(Member::class, 'admin');
        $this->assertTrue($object->canCreate($admin));

        $member = $this->objFromFixture(Member::class, 'default');
        $this->assertTrue($object->canCreate($member));
    }

    /**
     * Saving a NavigationColumn from code publishes nothing, because the column has no publish
     * hook: NavigationColumn neither uses PublishesOwnedRecords nor declares a write hook.
     *
     * The column does own its groups, so its findOwned() returns them and publishRecursive() on
     * the column (or on a SiteConfig that owns its columns) reaches their links. Core calls that
     * after a CMS save; a plain write() does not, so the link stays in draft here.
     *
     * @return void
     */
    public function testSavingANavigationColumnPublishesNothing(): void
    {
        $column = $this->objFromFixture(NavigationColumn::class, 'one');

        $group = NavigationGroup::create(['Title' => 'Group In Column', 'NavigationColumnID' => $column->ID]);
        $group->write();

        $link = ExternalLink::create([
            'LinkText' => 'Footer link',
            'ExternalUrl' => 'https://example.test/footer',
            'OwnerID' => $group->ID,
            'OwnerClass' => NavigationGroup::class,
            'OwnerRelation' => 'NavigationLinks',
        ]);
        $link->write();

        $this->assertSame(1, $column->NavigationGroups()->count());
        $this->assertSame(1, $group->NavigationLinks()->count());

        $this->assertContains('NavigationGroups', $column->config()->get('owns'));
        $this->assertSame(0, $column->FileTracking()->count());
        $this->assertSame(
            [$group->ID],
            $column->findOwned(false)->column('ID'),
            'The column owns exactly its group.'
        );

        $column->Title = 'Column One Renamed';
        $column->write();

        $this->assertFalse($link->isPublished());
    }

    /**
     * Deleting a column deletes its groups through $cascade_deletes, and each group's
     * onBeforeDelete() archives its links, so neither the group nor a published link survives.
     *
     * @return void
     */
    public function testDeletingAColumnDeletesItsGroupsAndArchivesTheirLinks(): void
    {
        $column = $this->objFromFixture(NavigationColumn::class, 'one');

        $group = NavigationGroup::create(['Title' => 'Group In Column', 'NavigationColumnID' => $column->ID]);
        $group->write();

        $link = ExternalLink::create([
            'LinkText' => 'Footer link',
            'ExternalUrl' => 'https://example.test/footer',
            'OwnerID' => $group->ID,
            'OwnerClass' => NavigationGroup::class,
            'OwnerRelation' => 'NavigationLinks',
        ]);
        $link->write();
        $link->publishRecursive();
        $this->assertTrue($link->isPublished(), 'Precondition: the link is live.');

        $groupID = $group->ID;
        $linkID = $link->ID;

        Versioned::withVersionedMode(function () use ($column, $groupID, $linkID): void {
            Versioned::set_stage(Versioned::DRAFT);

            $column->delete();

            $this->assertNull(NavigationGroup::get()->byID($groupID), 'The group must not survive its column.');
            $this->assertNull(
                Versioned::get_by_stage(Link::class, Versioned::DRAFT)->byID($linkID),
                'The link must not survive its column on Draft.'
            );
            $this->assertNull(
                Versioned::get_by_stage(Link::class, Versioned::LIVE)->byID($linkID),
                'The link must not survive its column on Live.'
            );
        });
    }

    /**
     * Owning NavigationGroups does not make duplicate() copy them. RecursivePublishable's
     * onBeforeDuplicate() falls back to $owns when cascade_duplicates is empty, so the column
     * pins cascade_duplicates to what that fallback produced before it owned its groups.
     *
     * @return void
     */
    public function testDuplicatingAColumnDoesNotCopyItsGroups(): void
    {
        $column = $this->objFromFixture(NavigationColumn::class, 'one');

        $group = NavigationGroup::create(['Title' => 'Group In Column', 'NavigationColumnID' => $column->ID]);
        $group->write();

        $groupCount = NavigationGroup::get()->count();
        $clone = $column->duplicate();

        $this->assertNotSame($column->ID, $clone->ID);
        $this->assertSame(0, $clone->NavigationGroups()->count(), 'The clone has no groups.');
        $this->assertSame($groupCount, NavigationGroup::get()->count(), 'No group was copied.');
        $this->assertSame(1, $column->NavigationGroups()->count(), 'The original keeps its group.');
        $this->assertSame(['FileTracking'], $column->config()->get('cascade_duplicates'));
    }
}
