<?php

namespace Dynamic\Base\Test\Tasks;

use Dynamic\Base\Model\NavigationGroup;
use Dynamic\Base\Tasks\RemoveOrphanedNavigationLinksTask;
use Dynamic\Base\Test\Model\DenyEditNavigationGroupStub;
use PHPUnit\Framework\Attributes\DataProvider;
use SilverStripe\Core\Extension;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Dev\TestOnly;
use SilverStripe\LinkField\Models\ExternalLink;
use SilverStripe\LinkField\Models\Link;
use SilverStripe\ORM\Queries\SQLSelect;
use SilverStripe\PolyExecution\PolyOutput;
use SilverStripe\SiteConfig\SiteConfig;
use SilverStripe\Versioned\Versioned;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Class RemoveOrphanedNavigationLinksTaskTest.
 */
class RemoveOrphanedNavigationLinksTaskTest extends SapphireTest
{
    /**
     * An owner ID no record in these tests has. Deleting a real group would not leave an orphan,
     * because NavigationGroup::onBeforeDelete() archives its links.
     */
    private const MISSING_ID = 999999;

    /**
     * @var bool
     */
    protected $usesDatabase = true;

    /**
     * @var array
     */
    protected static $extra_dataobjects = [
        DenyEditNavigationGroupStub::class,
    ];

    /**
     * @param string $ownerClass
     * @param int $ownerID
     * @param bool $publish
     * @return ExternalLink
     */
    private function createLink(string $ownerClass, int $ownerID, bool $publish = false): ExternalLink
    {
        $link = ExternalLink::create([
            'LinkText' => 'Footer link',
            'ExternalUrl' => 'https://example.test/footer',
            'OwnerID' => $ownerID,
            'OwnerClass' => $ownerClass,
            'OwnerRelation' => 'NavigationLinks',
        ]);
        $link->write();
        if ($publish) {
            $link->publishSingle();
        }

        return $link;
    }

    /**
     * @param string $class
     * @return NavigationGroup
     */
    private function createGroup(string $class = NavigationGroup::class): NavigationGroup
    {
        $group = $class::create(['Title' => 'Group']);
        $group->write();

        return $group;
    }

    /**
     * Run the task and assert the three counts it reports.
     *
     * @param int $archived
     * @param int $unattached
     * @param int $mixed
     * @return void
     */
    private function assertTaskReports(int $archived, int $unattached = 0, int $mixed = 0): void
    {
        $buffer = new BufferedOutput();
        $exitCode = RemoveOrphanedNavigationLinksTask::create()->run(
            new ArrayInput([]),
            new PolyOutput(PolyOutput::FORMAT_ANSI, wrappedOutput: $buffer)
        );
        $text = $buffer->fetch();

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertStringContainsString("Orphaned links archived: {$archived}\n", $text);
        $this->assertStringContainsString("Links with no owner ID, left in place: {$unattached}\n", $text);
        $this->assertStringContainsString(
            "Links orphaned on one stage only, left in place: {$mixed}\n",
            $text
        );
    }

    /**
     * @param Link $link
     * @param bool $draft
     * @param bool $live
     * @param string $message
     * @return void
     */
    private function assertStages(Link $link, bool $draft, bool $live, string $message): void
    {
        foreach ([Versioned::DRAFT => $draft, Versioned::LIVE => $live] as $stage => $expected) {
            $this->assertSame(
                $expected,
                Versioned::get_by_stage(Link::class, $stage)->byID($link->ID) !== null,
                "{$message} ({$stage})"
            );
        }
    }

    /**
     * The name the class docblock tells people to run.
     *
     * @return void
     */
    public function testCommandName(): void
    {
        $this->assertSame(
            'tasks:remove-orphaned-navigation-links',
            RemoveOrphanedNavigationLinksTask::getName()
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideReadingStages(): array
    {
        return [
            'reading Draft' => [Versioned::DRAFT],
            'reading Live' => [Versioned::LIVE],
        ];
    }

    /**
     * Orphans go from both stages whichever stage the task is run from, healthy links and links
     * with another kind of owner stay, and a second run finds nothing.
     *
     * @param string $readingStage
     * @return void
     */
    #[DataProvider('provideReadingStages')]
    public function testArchivesOrphansOnceAndLeavesOtherLinks(string $readingStage): void
    {
        $group = $this->createGroup();

        $published = $this->createLink(NavigationGroup::class, self::MISSING_ID, true);
        $draftOnly = $this->createLink(NavigationGroup::class, self::MISSING_ID);
        $liveOnly = $this->createLink(NavigationGroup::class, self::MISSING_ID, true);
        $liveOnly->deleteFromStage(Versioned::DRAFT);

        $healthy = $this->createLink(NavigationGroup::class, $group->ID, true);
        // The owner ID is missing here too, so only the owner class can be what protects it.
        $otherOwner = $this->createLink(SiteConfig::class, self::MISSING_ID, true);

        $this->assertStages($published, true, true, 'Precondition: published orphan');
        $this->assertStages($draftOnly, true, false, 'Precondition: draft-only orphan');
        $this->assertStages($liveOnly, false, true, 'Precondition: live-only orphan');

        Versioned::withVersionedMode(function () use ($readingStage): void {
            Versioned::set_stage($readingStage);
            $this->assertTaskReports(3);
            $this->assertTaskReports(0);
        });

        $this->assertStages($published, false, false, 'The published orphan is gone');
        $this->assertStages($draftOnly, false, false, 'The draft-only orphan is gone');
        $this->assertStages($liveOnly, false, false, 'The live-only orphan is gone');
        foreach ([$published, $draftOnly, $liveOnly] as $orphan) {
            $version = Versioned::get_latest_version(Link::class, $orphan->ID);
            $this->assertNotNull($version, 'An archived link keeps its version history');
            $this->assertSame('https://example.test/footer', $version->ExternalUrl);
        }

        $this->assertStages($healthy, true, true, 'The healthy link is untouched');
        $this->assertStages($otherOwner, true, true, 'A link with another owner class is untouched');
    }

    /**
     * A descendant of NavigationGroup is treated as a group, and an owner row of any class in the
     * hierarchy counts as existing, even when it is not the class the link recorded.
     *
     * @return void
     */
    public function testHandlesOwnersThatAreSubclassesOfNavigationGroup(): void
    {
        $group = $this->createGroup();
        $subclassGroup = $this->createGroup(DenyEditNavigationGroupStub::class);

        $orphan = $this->createLink(DenyEditNavigationGroupStub::class, self::MISSING_ID, true);
        $healthy = $this->createLink(DenyEditNavigationGroupStub::class, $subclassGroup->ID, true);
        $recordedAsParent = $this->createLink(NavigationGroup::class, $subclassGroup->ID, true);
        $recordedAsSubclass = $this->createLink(DenyEditNavigationGroupStub::class, $group->ID, true);

        $this->assertTaskReports(1);

        $this->assertStages($orphan, false, false, 'The orphan of a subclass is gone');
        $this->assertStages($healthy, true, true, 'The link of a subclass is untouched');
        $this->assertStages($recordedAsParent, true, true, 'Recorded as parent class, owner exists');
        $this->assertStages($recordedAsSubclass, true, true, 'Recorded as subclass, owner exists');
    }

    /**
     * With no groups at all, every attached link is an orphan and an OwnerID of 0 still is not.
     *
     * @return void
     */
    public function testLeavesAndCountsLinksThatWereNeverAttached(): void
    {
        $this->assertSame(0, NavigationGroup::get()->count(), 'Precondition: there are no groups.');

        $unattached = $this->createLink(NavigationGroup::class, 0, true);
        $orphan = $this->createLink(NavigationGroup::class, self::MISSING_ID);

        $this->assertTaskReports(1, 1);
        $this->assertTaskReports(0, 1);

        $this->assertStages($unattached, true, true, 'A link with no owner ID is untouched');
        $this->assertStages($orphan, false, false, 'The orphan is gone');
    }

    /**
     * Archiving clears both stages, so a link that is orphaned on one and owned on the other has to
     * stay, whichever stage holds the good row and whatever kind of owner it has.
     *
     * @return void
     */
    public function testLeavesAndCountsLinksOrphanedOnOneStageOnly(): void
    {
        $group = $this->createGroup();

        $healthyDraft = $this->createLink(NavigationGroup::class, self::MISSING_ID, true);
        $healthyDraft->OwnerID = $group->ID;
        $healthyDraft->write();

        $healthyLive = $this->createLink(NavigationGroup::class, $group->ID, true);
        $healthyLive->OwnerID = self::MISSING_ID;
        $healthyLive->write();

        $otherOwnerDraft = $this->createLink(NavigationGroup::class, self::MISSING_ID, true);
        $otherOwnerDraft->OwnerClass = SiteConfig::class;
        $otherOwnerDraft->write();

        $unattachedDraft = $this->createLink(NavigationGroup::class, self::MISSING_ID, true);
        $unattachedDraft->OwnerID = 0;
        $unattachedDraft->write();

        $this->assertTaskReports(0, 0, 4);

        $this->assertStages($healthyDraft, true, true, 'Owned on Draft, orphaned on Live');
        $this->assertStages($healthyLive, true, true, 'Orphaned on Draft, owned on Live');
        $this->assertStages($otherOwnerDraft, true, true, 'Other owner on Draft, orphaned on Live');
        $this->assertStages($unattachedDraft, true, true, 'No owner ID on Draft, orphaned on Live');
    }

    /**
     * A project extension that filters NavigationGroup queries must not make the links of a group it
     * hides look orphaned.
     *
     * @return void
     */
    public function testKeepsLinksOfAGroupHiddenFromTheOrm(): void
    {
        $group = $this->createGroup();
        $link = $this->createLink(NavigationGroup::class, $group->ID, true);
        $orphan = $this->createLink(NavigationGroup::class, self::MISSING_ID, true);

        NavigationGroup::add_extension(HideNavigationGroupsExtension::class);
        $this->assertNull(
            NavigationGroup::get()->byID($group->ID),
            'Precondition: the group is hidden from ORM queries.'
        );

        $this->assertTaskReports(1);

        $this->assertStages($link, true, true, 'The link of the hidden group is untouched');
        $this->assertStages($orphan, false, false, 'The orphan is gone');
    }
}

/**
 * Hides every NavigationGroup from ORM queries, as a tenant or access filter would.
 */
// phpcs:ignore PSR1.Classes.ClassDeclaration.MultipleClasses
class HideNavigationGroupsExtension extends Extension implements TestOnly
{
    /**
     * @param SQLSelect $query
     * @return void
     */
    protected function augmentSQL(SQLSelect $query): void
    {
        $query->addWhere('1 = 0');
    }
}
