<?php

namespace Dynamic\Base\Tasks;

use Dynamic\Base\Model\NavigationGroup;
use SilverStripe\Core\ClassInfo;
use SilverStripe\Dev\BuildTask;
use SilverStripe\LinkField\Models\Link;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\Queries\SQLSelect;
use SilverStripe\PolyExecution\PolyOutput;
use SilverStripe\Versioned\Versioned;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;

/**
 * Archives footer Link records whose owning NavigationGroup no longer exists.
 *
 * NavigationGroup::onBeforeDelete() archives a group's links with the group. Groups deleted before
 * that hook existed left their links behind with an OwnerID that points at nothing, and the CMS no
 * longer reaches those rows, because footer links are edited from their group's form. Run once after
 * upgrading; running it again is safe and archives nothing further.
 *
 *     vendor/bin/sake tasks:remove-orphaned-navigation-links
 *
 * A link is archived only when every stage it exists on, Draft and Live, has an OwnerClass of
 * NavigationGroup or a descendant and a non-zero OwnerID with no NavigationGroup row. An owner row
 * counts as existing whichever class in that hierarchy it has: the group's has_many matches links
 * recorded under a descendant class, and Link::Owner() finds a group of a descendant class, so a
 * mismatch either way can still be a link in use. Links owned by any other class are never touched.
 *
 * Two kinds of link are left in place and counted in the output for a person to review:
 * - an OwnerID of 0, which records that no group was ever attached rather than that one was deleted;
 * - an orphan on one stage whose row on the other stage is not, because archiving removes both.
 *
 * Archiving keeps the link's version history. A project that has removed Versioned from Link has no
 * history to keep, and its orphans are deleted outright.
 */
class RemoveOrphanedNavigationLinksTask extends BuildTask
{
    /**
     * @var string
     */
    protected static string $commandName = 'remove-orphaned-navigation-links';

    /**
     * @var string
     */
    protected string $title = 'Remove orphaned footer navigation links';

    /**
     * @var string
     */
    protected static string $description = 'Archives links, from Draft and Live, whose owning footer link group'
        . ' (NavigationGroup) no longer exists. Links with any other owner are not touched. Safe to run repeatedly.';

    /**
     * @param InputInterface $input
     * @param PolyOutput $output
     * @return int
     */
    protected function execute(InputInterface $input, PolyOutput $output): int
    {
        // Links are read before groups: a group and link created in between are then simply not
        // seen, where the reverse order would see the link but not its group.
        $linksByID = $this->getCandidateLinks();
        $groupIDs = $this->getExistingGroupIDs();

        $archived = 0;
        $unattached = 0;
        $mixed = 0;

        foreach ($linksByID as $linkID => $stageLinks) {
            $orphanedStages = 0;
            $unattachedStages = 0;
            foreach ($stageLinks as $link) {
                if (!is_a($link->OwnerClass, NavigationGroup::class, true)) {
                    continue;
                }
                if (!$link->OwnerID) {
                    $unattachedStages++;
                } elseif (!isset($groupIDs[$link->OwnerID])) {
                    $orphanedStages++;
                }
            }

            if ($orphanedStages === count($stageLinks)) {
                // Draft is collected first, so this is the Draft row unless only Live exists.
                $link = reset($stageLinks);
                $this->archiveLink($link);
                $output->writeln("Archived link #{$linkID} (missing group #{$link->OwnerID})");
                $archived++;
            } elseif ($orphanedStages > 0) {
                $output->writeln("Left link #{$linkID}: orphaned on one stage only");
                $mixed++;
            } elseif ($unattachedStages > 0) {
                $unattached++;
            }
        }

        $output->writeln("Orphaned links archived: {$archived}");
        $output->writeln("Links with no owner ID, left in place: {$unattached}");
        $output->writeln("Links orphaned on one stage only, left in place: {$mixed}");

        return Command::SUCCESS;
    }

    /**
     * Every link that names a NavigationGroup, or a descendant, as its owner on either stage. Each
     * is returned with all of its stage rows, including one that names a different owner.
     *
     * @return array<int, array<string, Link>> Link ID => stage => row, Draft first
     */
    private function getCandidateLinks(): array
    {
        $ownerClasses = array_values(ClassInfo::subclassesFor(NavigationGroup::class));
        $stages = [Versioned::DRAFT, Versioned::LIVE];

        $linkIDs = [];
        foreach ($stages as $stage) {
            $stageIDs = Versioned::get_by_stage(Link::class, $stage)
                ->filter('OwnerClass', $ownerClasses)
                ->column('ID');
            foreach ($stageIDs as $linkID) {
                $linkIDs[$linkID] = $linkID;
            }
        }

        if (!$linkIDs) {
            return [];
        }

        $links = [];
        foreach ($stages as $stage) {
            foreach (Versioned::get_by_stage(Link::class, $stage)->filter('ID', $linkIDs) as $link) {
                $links[$link->ID][$stage] = $link;
            }
        }

        return $links;
    }

    /**
     * IDs of every NavigationGroup row, of any class in the hierarchy. Read from the table rather
     * than the ORM so that a project extension which filters queries cannot hide a group and make
     * its links look orphaned. A project that has made groups Versioned has a Live table as well.
     *
     * @return array<int, int> keyed by ID
     */
    private function getExistingGroupIDs(): array
    {
        $group = NavigationGroup::singleton();
        $table = DataObject::getSchema()->baseDataTable(NavigationGroup::class);
        $tables = [$table];
        if ($group->hasExtension(Versioned::class)) {
            $tables[] = $group->stageTable($table, Versioned::LIVE);
        }

        $groupIDs = [];
        foreach (array_unique($tables) as $groupTable) {
            foreach (SQLSelect::create('"ID"', "\"{$groupTable}\"")->execute()->column('ID') as $groupID) {
                $groupIDs[(int) $groupID] = (int) $groupID;
            }
        }

        return $groupIDs;
    }

    /**
     * Remove a link from both stages, or outright when a project has removed Versioned from Link -
     * the same split NavigationGroup::onBeforeDelete() makes.
     *
     * @param Link $link
     * @return void
     */
    private function archiveLink(Link $link): void
    {
        if ($link->hasExtension(Versioned::class)) {
            $link->doArchive();
        } else {
            $link->delete();
        }
    }
}
