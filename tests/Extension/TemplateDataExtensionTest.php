<?php

namespace Dynamic\Base\Test\Extension;

use Dynamic\Base\Extension\TemplateDataExtension;
use Dynamic\Base\Model\NavigationColumn;
use Dynamic\Base\Model\NavigationGroup;
use Dynamic\Base\Model\SocialLink;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use ReflectionProperty;
use SilverStripe\Assets\Dev\TestAssetStore;
use SilverStripe\Assets\File;
use SilverStripe\Assets\Image;
use SilverStripe\Control\Director;
use SilverStripe\Core\Environment;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Core\Validation\ValidationException;
use SilverStripe\Dev\Deprecation;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Forms\FieldList;
use SilverStripe\LinkField\Models\ExternalLink;
use SilverStripe\Security\Security;
use SilverStripe\SiteConfig\SiteConfig;
use SilverStripe\SiteConfig\SiteConfigLeftAndMain;
use SilverStripe\Versioned\ChangeSet;
use SilverStripe\Versioned\Versioned;

class TemplateDataExtensionTest extends SapphireTest
{
    /**
     * @var string
     */
    protected static $fixture_file = '../fixtures.yml';

    /**
     * @var array
     */
    protected static $required_extensions = [
        SiteConfig::class => [
            TemplateDataExtension::class,
            TemplateDataExtensionTestFailingValidationExtension::class,
        ]
    ];

    /**
     * @var array
     */
    protected static $extra_dataobjects = [
        UnversionedOwnedStub::class,
        ThrowingSocialLink::class,
        DenyPublishSocialLinkStub::class,
        ThrowingCanEditSocialLinkStub::class,
        TemplateDataExtensionTestValidationGateOwnerStub::class,
    ];

    /**
     * A real 1x1 PNG, so File::setFromString() stores bytes the asset store can hash and the
     * FileHash column ends up populated. Used by the two #195 pin tests, which compare hashes
     * between stages and so need a working backend rather than a content-less File record.
     */
    private const PNG_RED = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1Pe'
        . 'AAAADElEQVR4nGPgktMAAACGAFG1S+AKAAAAAElFTkSuQmCC';

    /**
     * A second real 1x1 PNG, differing from PNG_RED in content only, i.e. in FileHash.
     */
    private const PNG_BLUE = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1Pe'
        . 'AAAADElEQVR4nGM4IacBAALAAQ/aQIG5AAAAAElFTkSuQmCC';

    protected function setUp(): void
    {
        parent::setUp();
        // The #195 pin tests below store real content and compare FileHash between stages, which
        // needs an asset backend. Activated for the whole class so no test writes into the real
        // store; the content-less Images the older tests create are unaffected.
        TestAssetStore::activate('AssetStorage');
    }

    protected function tearDown(): void
    {
        TestAssetStore::reset();
        parent::tearDown();
    }

    /**
     * DataObject::write() takes its onAfterSkippedWrite() branch, not onAfterWrite(),
     * when nothing about the record's own fields changed value - exactly what a real
     * "add a social link, click Save" edit produces: MultiLinkField saves the SocialLink
     * itself directly, so SiteConfig's own Save changes no SiteConfig-owned column. Both
     * hooks must publish owned records, or this is exactly the bug #174 exists to fix,
     * still reachable through the most common editing path.
     */
    public function testSocialLinksArePublishedOnWriteWithNoSiteConfigFieldChanges(): void
    {
        $siteConfig = $this->objFromFixture(SiteConfig::class, 'default');

        $socialLink = SocialLink::create([
            'SocialChannel' => 'facebook',
            'ExternalUrl' => 'https://facebook.example/profile',
            'OwnerID' => $siteConfig->ID,
            'OwnerClass' => SiteConfig::class,
            'OwnerRelation' => 'SocialLinks',
        ]);
        $socialLink->write();

        $this->assertFalse($socialLink->isPublished());

        // No mutation to any SiteConfig-owned field here - this must still publish.
        $siteConfig->write();

        $this->assertTrue($socialLink->isPublished());
    }

    /**
     * DataObject::preWrite() invokes this exact same onAfterSkippedWrite() hook on two
     * distinct branches: the genuine no-field-changes case, and the validate-and-reject
     * case, invoked immediately before re-throwing the ValidationException with nothing
     * actually persisted. Only the first should publish. Extension instances are Injector
     * singletons shared across every owner for the life of the process (see setOwner()/
     * clearOwner()'s ownerStack), so the gate can't be a flag set on the extension itself -
     * it has to ask the current owner directly, which is what this proves via a minimal
     * owner double rather than the extension's real SiteConfig owner.
     */
    public function testOnAfterSkippedWriteDoesNotPublishWhenOwnerFailsValidation(): void
    {
        $extension = new TemplateDataExtension();
        $owner = new TemplateDataExtensionTestValidationGateOwnerStub();
        $owner->isValid = false;
        $extension->setOwner($owner);

        $extension->onAfterSkippedWrite();

        $this->assertFalse($owner->findOwnedWasCalled);
    }

    /**
     * The other half of testOnAfterSkippedWriteDoesNotPublishWhenOwnerFailsValidation():
     * a validation-passing owner's genuine no-changes save must still publish.
     */
    public function testOnAfterSkippedWritePublishesWhenOwnerPassesValidation(): void
    {
        $extension = new TemplateDataExtension();
        $owner = new TemplateDataExtensionTestValidationGateOwnerStub();
        $owner->isValid = true;
        $extension->setOwner($owner);

        $extension->onAfterSkippedWrite();

        $this->assertTrue($owner->findOwnedWasCalled);
    }

    /**
     * The end-to-end counterpart to the two owner-double tests above: a real SiteConfig
     * write rejected by validate() must not publish a draft owned record, exercising
     * DataObject::preWrite()'s actual validation-rejection call to onAfterSkippedWrite()
     * rather than a stand-in for it.
     */
    public function testOnAfterSkippedWriteDoesNotPublishOnARealRejectedWrite(): void
    {
        $siteConfig = $this->objFromFixture(SiteConfig::class, 'default');

        $socialLink = SocialLink::create([
            'SocialChannel' => 'facebook',
            'ExternalUrl' => 'https://facebook.example/profile',
            'OwnerID' => $siteConfig->ID,
            'OwnerClass' => SiteConfig::class,
            'OwnerRelation' => 'SocialLinks',
        ]);
        $socialLink->write();

        TemplateDataExtensionTestFailingValidationExtension::$shouldFail = true;

        try {
            $siteConfig->write();
            $this->fail('Expected the forced validation failure to throw.');
        } catch (ValidationException $e) {
            // expected
        } finally {
            TemplateDataExtensionTestFailingValidationExtension::$shouldFail = false;
        }

        $this->assertFalse($socialLink->isPublished());
    }

    /**
     *
     */
    public function testGetCMSFields()
    {
        $object = Injector::inst()->create(SiteConfig::class);
        $fields = $object->getCMSFields();
        $this->assertInstanceOf(FieldList::class, $fields);
    }

    /**
     * Draft SocialLinks/UtilityLinks records should go live as soon as the owning SiteConfig is saved.
     */
    public function testSocialAndUtilityLinksArePublishedOnWrite(): void
    {
        $siteConfig = $this->objFromFixture(SiteConfig::class, 'default');

        $socialLink = SocialLink::create([
            'SocialChannel' => 'facebook',
            'ExternalUrl' => 'https://facebook.example/profile',
            'OwnerID' => $siteConfig->ID,
            'OwnerClass' => SiteConfig::class,
            'OwnerRelation' => 'SocialLinks',
        ]);
        $socialLink->write();

        $utilityLink = ExternalLink::create([
            'Title' => 'Contact',
            'ExternalUrl' => 'https://example.test/contact',
            'OwnerID' => $siteConfig->ID,
            'OwnerClass' => SiteConfig::class,
            'OwnerRelation' => 'UtilityLinks',
        ]);
        $utilityLink->write();

        $this->assertFalse($socialLink->isPublished());
        $this->assertFalse($utilityLink->isPublished());

        // Mutate a SiteConfig field so this specifically exercises the onAfterWrite()
        // branch of DataObject::write(); testSocialLinksArePublishedOnWriteWithNoSiteConfigFieldChanges()
        // below covers the onAfterSkippedWrite() branch a real "add a link, Save" click
        // usually takes instead.
        $siteConfig->Title = 'Updated Site Name';
        $siteConfig->write();

        $this->assertTrue($socialLink->isPublished());
        $this->assertTrue($utilityLink->isPublished());
    }

    /**
     * Logo/LogoRetina are has_one relations, also declared in $owns, and also Versioned
     * (Image extends the Versioned File) - they must be published the same way as the
     * has_many SocialLinks/UtilityLinks children.
     */
    public function testLogoAndLogoRetinaArePublishedOnWrite(): void
    {
        $siteConfig = $this->objFromFixture(SiteConfig::class, 'default');

        $logo = Image::create();
        $logo->Name = 'logo.png';
        $logo->write();

        $logoRetina = Image::create();
        $logoRetina->Name = 'logo-retina.png';
        $logoRetina->write();

        $this->assertFalse($logo->isPublished());
        $this->assertFalse($logoRetina->isPublished());

        $siteConfig->LogoID = $logo->ID;
        $siteConfig->LogoRetinaID = $logoRetina->ID;
        $siteConfig->write();

        $this->assertTrue($logo->isPublished());
        $this->assertTrue($logoRetina->isPublished());
    }

    /**
     * A change to an already-published child made after the first publish should also go live,
     * proving the hook isn't a first-publish-only side effect.
     */
    public function testChangesToAlreadyPublishedLinksArePublishedOnSubsequentWrites(): void
    {
        $siteConfig = $this->objFromFixture(SiteConfig::class, 'default');

        $socialLink = SocialLink::create([
            'SocialChannel' => 'facebook',
            'ExternalUrl' => 'https://facebook.example/profile',
            'OwnerID' => $siteConfig->ID,
            'OwnerClass' => SiteConfig::class,
            'OwnerRelation' => 'SocialLinks',
        ]);
        $socialLink->write();
        $siteConfig->Title = 'Updated Site Name';
        $siteConfig->write();

        $socialLink->ExternalUrl = 'https://facebook.example/updated';
        $socialLink->write();
        $siteConfig->Title = 'Updated Site Name Again';
        $siteConfig->write();

        $liveLink = Versioned::get_by_stage(SocialLink::class, Versioned::LIVE)->byID($socialLink->ID);
        $this->assertNotNull($liveLink, 'Expected a live version of the SocialLink to exist.');
        $this->assertSame('https://facebook.example/updated', $liveLink->ExternalUrl);
    }

    /**
     * A published child that hasn't changed since its last publish must not be re-published
     * on a subsequent, unrelated SiteConfig save (avoids writing a redundant Version/ChangeSet
     * per link on every save).
     */
    public function testUnmodifiedPublishedLinksAreNotRepublishedOnWrite(): void
    {
        $siteConfig = $this->objFromFixture(SiteConfig::class, 'default');

        $socialLink = SocialLink::create([
            'SocialChannel' => 'facebook',
            'ExternalUrl' => 'https://facebook.example/profile',
            'OwnerID' => $siteConfig->ID,
            'OwnerClass' => SiteConfig::class,
            'OwnerRelation' => 'SocialLinks',
        ]);
        $socialLink->write();
        $siteConfig->Title = 'Updated Site Name';
        $siteConfig->write();

        // publishRecursive() always writes a new ChangeSet record, even when nothing about the
        // link changed, so a version-number comparison alone wouldn't reveal a redundant
        // republish. Counting ChangeSets is what actually exposes it.
        $changeSetCountBefore = ChangeSet::get()->count();

        $siteConfig->Title = 'Updated Site Name Again';
        $siteConfig->write();

        $changeSetCountAfter = ChangeSet::get()->count();

        $this->assertSame($changeSetCountBefore, $changeSetCountAfter);
    }

    /**
     * When one of several links has been modified and the others haven't, only the
     * modified one should be republished on a SiteConfig save.
     */
    public function testOnlyModifiedLinksAreRepublishedWhenSiblingsAreUnmodified(): void
    {
        $siteConfig = $this->objFromFixture(SiteConfig::class, 'default');

        $unmodifiedLink = SocialLink::create([
            'SocialChannel' => 'facebook',
            'ExternalUrl' => 'https://facebook.example/profile',
            'OwnerID' => $siteConfig->ID,
            'OwnerClass' => SiteConfig::class,
            'OwnerRelation' => 'SocialLinks',
        ]);
        $unmodifiedLink->write();

        $modifiedLink = SocialLink::create([
            'SocialChannel' => 'instagram',
            'ExternalUrl' => 'https://instagram.example/profile',
            'OwnerID' => $siteConfig->ID,
            'OwnerClass' => SiteConfig::class,
            'OwnerRelation' => 'SocialLinks',
        ]);
        $modifiedLink->write();

        $siteConfig->Title = 'Updated Site Name';
        $siteConfig->write();

        // Both links are now published and unmodified; change only one before the next save.
        $modifiedLink->ExternalUrl = 'https://instagram.example/updated';
        $modifiedLink->write();

        $changeSetCountBefore = ChangeSet::get()->count();

        $siteConfig->Title = 'Updated Site Name Again';
        $siteConfig->write();

        $changeSetCountAfter = ChangeSet::get()->count();

        // Exactly one new ChangeSet - for the modified link. The unmodified sibling must
        // not be republished alongside it.
        $this->assertSame($changeSetCountBefore + 1, $changeSetCountAfter);

        $liveModifiedLink = Versioned::get_by_stage(SocialLink::class, Versioned::LIVE)->byID($modifiedLink->ID);
        $this->assertNotNull($liveModifiedLink, 'Expected a live version of the modified SocialLink to exist.');
        $this->assertSame('https://instagram.example/updated', $liveModifiedLink->ExternalUrl);
    }

    /**
     * SiteConfig with no Social/Utility links attached should write without error.
     */
    public function testWritingSiteConfigWithNoLinksDoesNotError(): void
    {
        $siteConfig = SiteConfig::create(['Title' => 'Empty SiteConfig']);
        $siteConfig->write();

        $this->assertTrue($siteConfig->isInDB());
    }

    /**
     * A child lacking the Versioned extension must be skipped without an exception.
     *
     * Uses a plain, non-Versioned $extra_dataobjects stub rather than a mock: the stub
     * declares no isModifiedOnDraft() (Versioned-only - unlike publishRecursive(), which
     * RecursivePublishable adds to every DataObject regardless of Versioned), so if the
     * hasExtension(Versioned::class) guard didn't return early, the very next call in
     * publishOwnedRecord() would fatal with "Call to undefined method" instead of
     * returning cleanly and logging nothing.
     */
    public function testPublishOwnedRecordSkipsChildWithoutVersionedExtension(): void
    {
        $extension = new TemplateDataExtension();

        $stub = UnversionedOwnedStub::create();
        $stub->write();

        $logger = new TemplateDataExtensionTestSpyLogger();
        Injector::inst()->registerService($logger, LoggerInterface::class);

        $method = new ReflectionMethod(TemplateDataExtension::class, 'publishOwnedRecord');
        $method->invoke($extension, $stub);

        $this->assertFalse($stub->hasExtension(Versioned::class));
        $this->assertEmpty($logger->records);
    }

    /**
     * A non-ValidationException raised by publishRecursive() must be logged (with the
     * exception itself as log context, not just its message) and swallowed rather than
     * propagated - one bad record shouldn't be able to abort the whole SiteConfig save.
     */
    public function testPublishOwnedRecordLogsAndSwallowsNonValidationFailures(): void
    {
        $siteConfig = $this->objFromFixture(SiteConfig::class, 'default');

        $extension = new TemplateDataExtension();
        $extension->setOwner($siteConfig);

        $link = ThrowingSocialLink::create([
            'SocialChannel' => 'facebook',
            'ExternalUrl' => 'https://facebook.example/profile',
            'FailureMode' => 'generic',
        ]);
        $link->write();

        $logger = new TemplateDataExtensionTestSpyLogger();
        Injector::inst()->registerService($logger, LoggerInterface::class);

        $method = new ReflectionMethod(TemplateDataExtension::class, 'publishOwnedRecord');
        $method->invoke($extension, $link);

        $this->assertFalse($link->isPublished());
        $this->assertCount(1, $logger->records);
        $this->assertSame('error', $logger->records[0]['level']);
        $this->assertArrayHasKey('exception', $logger->records[0]['context']);
        $this->assertInstanceOf(\RuntimeException::class, $logger->records[0]['context']['exception']);
    }

    /**
     * A ValidationException raised by publishRecursive() is logged and swallowed exactly
     * like any other exception, not re-thrown - see publishOwnedRecords() for why
     * re-throwing from inside a DataObject::write() call is unsafe (the row is already
     * committed by the time onAfterWrite()/onAfterSkippedWrite() run, so an exception
     * thrown there skips write()'s own isChanged()/cache bookkeeping).
     */
    public function testPublishOwnedRecordLogsAndSwallowsValidationFailuresToo(): void
    {
        $siteConfig = $this->objFromFixture(SiteConfig::class, 'default');

        $extension = new TemplateDataExtension();
        $extension->setOwner($siteConfig);

        $link = ThrowingSocialLink::create([
            'SocialChannel' => 'facebook',
            'ExternalUrl' => 'https://facebook.example/profile',
            'FailureMode' => 'validation',
        ]);
        $link->write();

        $logger = new TemplateDataExtensionTestSpyLogger();
        Injector::inst()->registerService($logger, LoggerInterface::class);

        $method = new ReflectionMethod(TemplateDataExtension::class, 'publishOwnedRecord');
        $method->invoke($extension, $link);

        $this->assertFalse($link->isPublished());
        $this->assertCount(1, $logger->records);
        $this->assertSame('error', $logger->records[0]['level']);
        $this->assertArrayHasKey('exception', $logger->records[0]['context']);
        $this->assertInstanceOf(ValidationException::class, $logger->records[0]['context']['exception']);
    }

    /**
     * A sibling that publishes cleanly must still go live even when another owned record's
     * publishRecursive() throws a non-ValidationException - and the SiteConfig save itself
     * must still succeed. Proves the per-object isolation onAfterWrite() relies on: the
     * failing record is created (and therefore iterated by findOwned()) first, since a
     * loop that aborted on the first failure would still pass this test if the good
     * record happened to be processed before the bad one. This ordering is deterministic,
     * not incidental: Link declares `default_sort = 'Sort'`, and Link::onBeforeWrite()
     * assigns each new record the next Sort value, so creation order is iteration order.
     */
    public function testOnAfterWritePublishesSiblingsWhenOneFailsWithNonValidationException(): void
    {
        $siteConfig = $this->objFromFixture(SiteConfig::class, 'default');

        $badLink = ThrowingSocialLink::create([
            'SocialChannel' => 'instagram',
            'ExternalUrl' => 'https://instagram.example/profile',
            'OwnerID' => $siteConfig->ID,
            'OwnerClass' => SiteConfig::class,
            'OwnerRelation' => 'SocialLinks',
            'FailureMode' => 'generic',
        ]);
        $badLink->write();

        $goodLink = SocialLink::create([
            'SocialChannel' => 'facebook',
            'ExternalUrl' => 'https://facebook.example/profile',
            'OwnerID' => $siteConfig->ID,
            'OwnerClass' => SiteConfig::class,
            'OwnerRelation' => 'SocialLinks',
        ]);
        $goodLink->write();

        // Registering a spy keeps the expected publish-failure log line out of the real
        // configured logger during this run.
        Injector::inst()->registerService(new TemplateDataExtensionTestSpyLogger(), LoggerInterface::class);

        $siteConfig->Title = 'Updated Site Name';
        $siteConfig->write();

        $this->assertTrue($siteConfig->isInDB());
        $this->assertTrue($goodLink->isPublished());
        $this->assertFalse($badLink->isPublished());
    }

    /**
     * A ValidationException from one owned record must not stop its siblings from being
     * published, and must not stop SiteConfig::write() itself from succeeding either - see
     * publishOwnedRecords() for why a publish failure is never re-thrown out of these
     * hooks. As above, the failing record is created (and therefore iterated) first, so
     * this only passes if the loop genuinely keeps going after catching the exception.
     */
    public function testOnAfterWritePublishesSiblingsWhenOneFailsWithValidationException(): void
    {
        $siteConfig = $this->objFromFixture(SiteConfig::class, 'default');

        $badLink = ThrowingSocialLink::create([
            'SocialChannel' => 'instagram',
            'ExternalUrl' => 'https://instagram.example/profile',
            'OwnerID' => $siteConfig->ID,
            'OwnerClass' => SiteConfig::class,
            'OwnerRelation' => 'SocialLinks',
            'FailureMode' => 'validation',
        ]);
        $badLink->write();

        $goodLink = SocialLink::create([
            'SocialChannel' => 'facebook',
            'ExternalUrl' => 'https://facebook.example/profile',
            'OwnerID' => $siteConfig->ID,
            'OwnerClass' => SiteConfig::class,
            'OwnerRelation' => 'SocialLinks',
        ]);
        $goodLink->write();

        // Registering a spy keeps the expected publish-failure log line out of the real
        // configured logger during this run.
        Injector::inst()->registerService(new TemplateDataExtensionTestSpyLogger(), LoggerInterface::class);

        $siteConfig->Title = 'Updated Site Name';
        $siteConfig->write();

        $this->assertTrue($siteConfig->isInDB());
        $this->assertTrue($goodLink->isPublished());
        $this->assertFalse($badLink->isPublished());
    }

    /**
     * Guards against Versioned::withVersionedMode()'s Stage.Draft pin in
     * publishOwnedRecords() being simplified away: every other test in this class runs
     * under SapphireTest's default draft reading mode, so all of them would still pass
     * even without the pin. This one explicitly forces Stage.Live as the ambient reading
     * mode before saving - a draft-only owned record must still be found and published.
     */
    public function testOwnedRecordsPublishEvenWhenAmbientReadingModeIsLive(): void
    {
        $siteConfig = $this->objFromFixture(SiteConfig::class, 'default');

        $socialLink = SocialLink::create([
            'SocialChannel' => 'facebook',
            'ExternalUrl' => 'https://facebook.example/profile',
            'OwnerID' => $siteConfig->ID,
            'OwnerClass' => SiteConfig::class,
            'OwnerRelation' => 'SocialLinks',
        ]);
        $socialLink->write();

        $this->assertFalse($socialLink->isPublished());

        Versioned::withVersionedMode(function () use ($siteConfig): void {
            Versioned::set_stage(Versioned::LIVE);

            $siteConfig->Title = 'Updated Site Name';
            $siteConfig->write();
        });

        $this->assertTrue($socialLink->isPublished());
    }

    /**
     * #187: saving SiteConfig must not publish an owned record the current member has no
     * publish rights on.
     *
     * The bypass is real and not theoretical: publishRecursive() hands an inferred ChangeSet
     * to ChangeSet::publish(), which never consults canPublish() - its own docblock says the
     * caller must. Before #174 nothing published these records at all, so this only became
     * reachable with that fix; the whole point of this test is that a member who can save
     * SiteConfig cannot, on the strength of that right alone, push a SocialLink live.
     *
     * Uses the module's real permission model rather than a stub: the member holds
     * EDIT_SITECONFIG (so SiteConfig::canEdit() passes and the save itself works) but not
     * Social_CRUD, which is what SocialLink::canEdit() - and therefore Versioned::canPublish()
     * for a non-ADMIN member - requires.
     *
     * The explicit non-ADMIN login is load-bearing, not decoration: SapphireTest::setUp() logs
     * in as ADMIN for every test in this class because a fixture file is present, and
     * Versioned::canPublish() short-circuits true for ADMIN before it consults extensions or
     * canEdit(). Logged in as ADMIN this test would pass with no guard present at all.
     */
    public function testOwnedRecordIsNotPublishedWhenCurrentMemberCannotPublish(): void
    {
        $this->logInWithPermission('EDIT_SITECONFIG');

        $siteConfig = $this->objFromFixture(SiteConfig::class, 'default');

        $socialLink = SocialLink::create([
            'SocialChannel' => 'facebook',
            'ExternalUrl' => 'https://facebook.example/profile',
            'OwnerID' => $siteConfig->ID,
            'OwnerClass' => SiteConfig::class,
            'OwnerRelation' => 'SocialLinks',
        ]);
        $socialLink->write();

        $this->assertFalse($socialLink->isPublished());
        $this->assertFalse(
            $socialLink->canPublish(),
            'Precondition: this member must not be able to publish the link.'
        );

        $logger = new TemplateDataExtensionTestSpyLogger();
        Injector::inst()->registerService($logger, LoggerInterface::class);

        $siteConfig->Title = 'Updated Site Name';
        $siteConfig->write();

        // Re-read the persisted row rather than asserting isInDB() on the fixture object we
        // already hold, which would be true even if write() persisted nothing.
        $this->assertSame(
            'Updated Site Name',
            SiteConfig::get()->byID($siteConfig->ID)->Title,
            'The SiteConfig save itself must still succeed.'
        );
        $this->assertFalse($socialLink->isPublished(), 'A record the member cannot publish must stay in draft.');
        $this->assertNull(
            Versioned::get_by_stage(SocialLink::class, Versioned::LIVE)->byID($socialLink->ID),
            'No live row must be written for a record whose publish was skipped.'
        );

        // Filtered for the skip line rather than counting every record, so an unrelated log line
        // emitted during the write can't fail this test for a reason it isn't asserting about -
        // the same shape every other test in this class uses.
        $skipLines = array_values(array_filter(
            $logger->records,
            fn (array $record): bool => str_contains($record['message'], 'Skipped publishing')
        ));
        $this->assertCount(1, $skipLines, 'Exactly the one denial must be logged.');
        $this->assertSame('warning', $skipLines[0]['level']);
        $this->assertStringContainsString(SocialLink::class, $skipLines[0]['message']);
        $this->assertSame(
            [],
            array_values(array_filter($logger->records, fn (array $r): bool => $r['level'] === 'error')),
            'A deliberate skip must not be logged at error level.'
        );
    }

    /**
     * A denial must be per-record, not per-write: a permitted sibling in the same SiteConfig
     * save still goes live while its sibling is skipped, and the SiteConfig save still
     * succeeds. Mirrors the isolation the existing exception-handling tests prove for
     * failures, on the permission branch instead.
     *
     * The permitted sibling is a plain SocialLink and the denied one a
     * DenyPublishSocialLinkStub with its flag set, so the two differ only in canPublish() -
     * both members and both record types otherwise resolve permission the same way here. The
     * member holds Social_CRUD so the sibling is genuinely permitted, isolating the
     * difference to the single denied record. Created denied-first, following the same
     * deterministic iteration ordering the sibling-isolation tests above rely on.
     */
    public function testDeniedOwnedRecordDoesNotBlockPermittedSiblingOnSameWrite(): void
    {
        $this->logInWithPermission(['EDIT_SITECONFIG', 'Social_CRUD']);

        $siteConfig = $this->objFromFixture(SiteConfig::class, 'default');

        $deniedLink = DenyPublishSocialLinkStub::create([
            'SocialChannel' => 'instagram',
            'ExternalUrl' => 'https://instagram.example/profile',
            'OwnerID' => $siteConfig->ID,
            'OwnerClass' => SiteConfig::class,
            'OwnerRelation' => 'SocialLinks',
            'DenyPublish' => true,
        ]);
        $deniedLink->write();

        $allowedLink = SocialLink::create([
            'SocialChannel' => 'facebook',
            'ExternalUrl' => 'https://facebook.example/profile',
            'OwnerID' => $siteConfig->ID,
            'OwnerClass' => SiteConfig::class,
            'OwnerRelation' => 'SocialLinks',
        ]);
        $allowedLink->write();

        $this->assertFalse($deniedLink->canPublish(), 'Precondition: the denied link must not be publishable.');
        $this->assertTrue($allowedLink->canPublish(), 'Precondition: the sibling must be publishable.');

        $logger = new TemplateDataExtensionTestSpyLogger();
        Injector::inst()->registerService($logger, LoggerInterface::class);

        $siteConfig->Title = 'Updated Site Name';
        $siteConfig->write();

        $this->assertTrue($siteConfig->isInDB());
        $this->assertFalse($deniedLink->isPublished(), 'The denied record must stay in draft.');
        $this->assertTrue($allowedLink->isPublished(), 'The permitted sibling must still publish.');

        $skipLines = array_values(array_filter(
            $logger->records,
            fn (array $record): bool => str_contains($record['message'], 'Skipped publishing')
        ));
        $this->assertCount(1, $skipLines, 'Only the denied record may be skipped.');
        $this->assertStringContainsString(
            DenyPublishSocialLinkStub::class,
            $skipLines[0]['message'],
            'The skip must name the record it skipped, not the permitted sibling.'
        );
    }

    /**
     * Regression guard for #174: an ADMIN must still have every owned record published,
     * including one that denies canEdit() outright. Versioned::canPublish() short-circuits
     * true for ADMIN before it ever consults canEdit(), so the guard added for #187 must not
     * turn into a blanket block for administrators - if it did, #174 would regress for the
     * commonest CMS user at the same time.
     */
    public function testAdminStillPublishesEveryOwnedRecord(): void
    {
        $this->logInWithPermission('ADMIN');

        $siteConfig = $this->objFromFixture(SiteConfig::class, 'default');

        $deniedLink = DenyPublishSocialLinkStub::create([
            'SocialChannel' => 'instagram',
            'ExternalUrl' => 'https://instagram.example/profile',
            'OwnerID' => $siteConfig->ID,
            'OwnerClass' => SiteConfig::class,
            'OwnerRelation' => 'SocialLinks',
            'DenyPublish' => true,
        ]);
        $deniedLink->write();

        $allowedLink = SocialLink::create([
            'SocialChannel' => 'facebook',
            'ExternalUrl' => 'https://facebook.example/profile',
            'OwnerID' => $siteConfig->ID,
            'OwnerClass' => SiteConfig::class,
            'OwnerRelation' => 'SocialLinks',
        ]);
        $allowedLink->write();

        $this->assertTrue(
            $deniedLink->canPublish(),
            'Precondition: ADMIN short-circuits canPublish() for a record that denies canEdit().'
        );

        $logger = new TemplateDataExtensionTestSpyLogger();
        Injector::inst()->registerService($logger, LoggerInterface::class);

        $siteConfig->Title = 'Updated Site Name';
        $siteConfig->write();

        $this->assertTrue($deniedLink->isPublished(), 'ADMIN must publish the record that denies canEdit().');
        $this->assertTrue($allowedLink->isPublished());
        $this->assertSame([], array_values(array_filter(
            $logger->records,
            fn (array $record): bool => str_contains($record['message'], 'Skipped publishing')
        )), 'Nothing may be skipped for an ADMIN.');
    }

    /**
     * #187, the half of the fix that is easy to miss: the guard covers every record type in
     * $owns, and Logo/LogoRetina resolve permission completely differently from SocialLink.
     * File::canEdit() (and so Versioned::canPublish() for a non-ADMIN member) requires
     * FILE_EDIT_ALL, which CMS_ACCESS_AssetAdmin deliberately is not.
     *
     * Scope note, so this is not read as more than it is: it pins the guard at the record level.
     * It is NOT evidence a CMS user reaches this by uploading - AssetAdmin gates uploads on
     * File::canCreate() and file selection on canEdit(), so a member with no asset rights usually
     * cannot get the file in at all. Image::create()/write() here bypasses canCreate() on purpose,
     * standing in for the reachable form: a file that got in earlier, under permissions it no longer
     * has. docs/SocialLinks.md says the same in user terms. Takes the onAfterWrite() branch, since
     * assigning LogoID changes a SiteConfig-owned column.
     */
    public function testLogoIsNotPublishedWhenMemberCannotPublishAssets(): void
    {
        $this->logInWithPermission(['EDIT_SITECONFIG', 'CMS_ACCESS_AssetAdmin']);

        $siteConfig = $this->objFromFixture(SiteConfig::class, 'default');

        $logo = Image::create();
        $logo->Name = 'logo.png';
        $logo->write();

        $this->assertFalse($logo->isPublished());
        $this->assertFalse(
            $logo->canPublish(),
            'Precondition: EDIT_SITECONFIG plus CMS_ACCESS_AssetAdmin must not imply FILE_EDIT_ALL.'
        );

        $logger = new TemplateDataExtensionTestSpyLogger();
        Injector::inst()->registerService($logger, LoggerInterface::class);

        $siteConfig->LogoID = $logo->ID;
        $siteConfig->write();

        // Re-read the persisted row, not the in-memory object, so this fails if the write
        // itself stopped persisting.
        $this->assertSame(
            $logo->ID,
            (int) SiteConfig::get()->byID($siteConfig->ID)->LogoID,
            'The SiteConfig save must still succeed.'
        );
        $this->assertFalse($logo->isPublished(), 'A logo the member cannot publish must stay in draft.');
        $this->assertNull(
            Versioned::get_by_stage(Image::class, Versioned::LIVE)->byID($logo->ID),
            'No live row must exist for the unpublished logo.'
        );

        $skipLines = array_values(array_filter(
            $logger->records,
            fn (array $record): bool => str_contains($record['message'], 'Skipped publishing')
        ));
        $this->assertCount(1, $skipLines);
        $this->assertStringContainsString(Image::class, $skipLines[0]['message']);
    }

    /**
     * The other side of the Logo boundary, so the test above cannot pass for the wrong reason
     * (a blanket block on Images would satisfy it). FILE_EDIT_ALL is what moves it: the same
     * restricted role plus that one code publishes the logo, and logs nothing.
     */
    public function testLogoPublishesWhenMemberHasFileEditAll(): void
    {
        $this->logInWithPermission(['EDIT_SITECONFIG', 'FILE_EDIT_ALL']);

        $siteConfig = $this->objFromFixture(SiteConfig::class, 'default');

        $logo = Image::create();
        $logo->Name = 'logo-publish.png';
        $logo->write();

        $this->assertTrue($logo->canPublish(), 'Precondition: FILE_EDIT_ALL must grant publish.');

        $logger = new TemplateDataExtensionTestSpyLogger();
        Injector::inst()->registerService($logger, LoggerInterface::class);

        $siteConfig->LogoID = $logo->ID;
        $siteConfig->write();

        $this->assertTrue($logo->isPublished(), 'FILE_EDIT_ALL must let the logo publish.');
        $this->assertSame([], array_values(array_filter(
            $logger->records,
            fn (array $record): bool => str_contains($record['message'], 'Skipped publishing')
        )));
    }

    /**
     * #220: the trait's canPublish() gate covers programmatic writes only. A CMS save also runs
     * core's RecursivePublishableHandler::onAfterSave(), attached to every LeftAndMain, which calls
     * publishRecursive() on an unversioned record with no permission check. That is the framework's
     * intended publish-on-save, documented in docs/en/index.md under "Publishing on save", and this
     * pins it: the Logo the trait left in draft goes live on the CMS hook, while the trait's
     * "Skipped publishing ... left in draft" line stays in the log.
     */
    public function testCmsSavePublishesOwnedRecordsRegardlessOfCanPublish(): void
    {
        $this->logInWithPermission(['EDIT_SITECONFIG', 'CMS_ACCESS_AssetAdmin']);

        $siteConfig = $this->objFromFixture(SiteConfig::class, 'default');

        $logo = Image::create();
        $logo->Name = 'logo-cms-save.png';
        $logo->write();

        $this->assertFalse(
            $logo->canPublish(),
            'Precondition: the member has no FILE_EDIT_ALL, so canPublish() denies the logo.'
        );

        $logger = new TemplateDataExtensionTestSpyLogger();
        Injector::inst()->registerService($logger, LoggerInterface::class);

        $siteConfig->LogoID = $logo->ID;
        $siteConfig->write();

        $this->assertFalse($logo->isPublished(), 'The trait gate leaves the logo in draft on write().');

        // What LeftAndMain::save() does after the write.
        (new SiteConfigLeftAndMain())->extend('onAfterSave', $siteConfig);

        $this->assertNotNull(
            Versioned::get_by_stage(Image::class, Versioned::LIVE)->byID($logo->ID),
            'The CMS save hook publishes the logo whatever canPublish() says.'
        );
        $this->assertCount(1, array_values(array_filter(
            $logger->records,
            fn (array $record): bool => str_contains($record['message'], 'Skipped publishing')
        )), 'The trait still logs its skip, although the logo is now live.');
    }

    /**
     * The hole that a "no current member means a trusted process" carve-out would leave open:
     * SiteConfig::write() enforces no permission of its own - EDIT_SITECONFIG is checked by the
     * CMS controller, not by write() - so these hooks fire on an unauthenticated write from any
     * caller, including framework code such as SiteConfig::make_site_config(). With no member and
     * no gate, every draft record parked by the denial above would flush live in one save.
     *
     * So the exemption is CLI-with-no-member, not no-member simpliciter, and this test pins the
     * non-CLI half. PHPUnit runs on the CLI sapi, so Director::is_cli() would be true and the
     * exemption would apply; the context has to be switched, and Environment::$isCliOverride is the
     * only way - a private static with no setter, so reflection it is. That coupling is deliberate:
     * the alternative of extracting a shouldCheckPublishPermission() seam and overriding it would
     * stop this test exercising the real branch production takes. A framework rename would surface as
     * a ReflectionException - a loud maintenance signal, not a silent pass - and the finally block
     * plus the postcondition assertion below stop it leaking either way.
     */
    public function testOwnedRecordIsNotPublishedOnAnUnauthenticatedWebRequest(): void
    {
        $this->logInWithPermission('ADMIN');

        $siteConfig = $this->objFromFixture(SiteConfig::class, 'default');

        $socialLink = SocialLink::create([
            'SocialChannel' => 'facebook',
            'ExternalUrl' => 'https://facebook.example/profile',
            'OwnerID' => $siteConfig->ID,
            'OwnerClass' => SiteConfig::class,
            'OwnerRelation' => 'SocialLinks',
        ]);
        $socialLink->write();

        $this->assertFalse($socialLink->isPublished());

        $this->logOut();
        $this->assertNull(Security::getCurrentUser(), 'Precondition: no current member.');

        // setAccessible() is unnecessary and a no-op on this PHP (composer.json requires ^8.3).
        $isCli = new ReflectionProperty(Environment::class, 'isCliOverride');
        // Captured rather than assumed - the restore must put back whatever was there, not a
        // hardcoded null, so this test cannot quietly rewrite the process's CLI state.
        $wasCli = $isCli->getValue(null);
        $isCli->setValue(null, false);

        try {
            $this->assertFalse(Director::is_cli(), 'Precondition: pretending to be a web request.');

            $logger = new TemplateDataExtensionTestSpyLogger();
            Injector::inst()->registerService($logger, LoggerInterface::class);

            $extension = new TemplateDataExtension();
            $extension->setOwner($siteConfig);

            $method = new ReflectionMethod(TemplateDataExtension::class, 'publishOwnedRecord');
            $method->invoke($extension, $socialLink);

            $this->assertFalse(
                $socialLink->isPublished(),
                'An unauthenticated non-CLI write must not publish an owned record.'
            );

            $skipLines = array_values(array_filter(
                $logger->records,
                fn (array $record): bool => str_contains($record['message'], 'Skipped publishing')
            ));
            $this->assertCount(1, $skipLines);
        } finally {
            $isCli->setValue(null, $wasCli);
        }

        // Asserted against the captured value only - asserting is_cli() here would hardcode the
        // expectation that this process is CLI, which is the very assumption the capture above
        // exists to avoid, and would fail a correct restore in a non-CLI test runner.
        $this->assertSame(
            $wasCli,
            $isCli->getValue(null),
            'Postcondition: Environment::$isCliOverride must hold the value it had before.'
        );
    }

    /**
     * The denial must also hold on the onAfterSkippedWrite() branch, not only on the
     * onAfterWrite() branch the other end-to-end permission tests take. SiteConfig is mutated
     * here in no way at all, which is exactly what makes write() take onAfterSkippedWrite() -
     * the branch onAfterSkippedWrite()'s own docblock argues is the one a real
     * "add a link, click Save" takes.
     */
    public function testOwnedRecordIsNotPublishedOnTheSkippedWriteBranchEither(): void
    {
        $this->logInWithPermission('EDIT_SITECONFIG');

        $siteConfig = $this->objFromFixture(SiteConfig::class, 'default');

        $socialLink = SocialLink::create([
            'SocialChannel' => 'facebook',
            'ExternalUrl' => 'https://facebook.example/profile',
            'OwnerID' => $siteConfig->ID,
            'OwnerClass' => SiteConfig::class,
            'OwnerRelation' => 'SocialLinks',
        ]);
        $socialLink->write();

        $this->assertFalse($socialLink->isPublished());

        $logger = new TemplateDataExtensionTestSpyLogger();
        Injector::inst()->registerService($logger, LoggerInterface::class);

        // No mutation of any SiteConfig-owned field - this is the skipped-write branch.
        $siteConfig->write();

        $this->assertTrue($siteConfig->isInDB());
        $this->assertFalse(
            $socialLink->isPublished(),
            'The guard must apply on the onAfterSkippedWrite() branch too.'
        );
        $this->assertCount(1, array_values(array_filter(
            $logger->records,
            fn (array $record): bool => str_contains($record['message'], 'Skipped publishing')
        )));
    }

    /**
     * The third row of the permissions table in docs/SocialLinks.md - UtilityLinks - had no test
     * while the SocialLink and Logo rows each had two, which left the table asking a reader to trust
     * an untested claim. It also pins what that row really means: a plain link record delegates its
     * canEdit() to its owner (Link::canPerformAction()), so canPublish() on a UtilityLink resolves
     * to SiteConfig::canEdit(), and anyone who can save Site Settings can by definition publish its
     * utility links. For this record type the #187 gate is therefore a no-op rather than a gate, and
     * this is the test that says so - a UtilityLink owned by a non-ADMIN EDIT_SITECONFIG member goes
     * live and logs no skip.
     */
    public function testUtilityLinkPublishesForAnyMemberWhoCanEditSiteConfig(): void
    {
        $this->logInWithPermission('EDIT_SITECONFIG');

        $siteConfig = $this->objFromFixture(SiteConfig::class, 'default');

        $utilityLink = ExternalLink::create([
            'Title' => 'Contact',
            'ExternalUrl' => 'https://example.test/contact',
            'OwnerID' => $siteConfig->ID,
            'OwnerClass' => SiteConfig::class,
            'OwnerRelation' => 'UtilityLinks',
        ]);
        $utilityLink->write();

        $this->assertFalse($utilityLink->isPublished());
        $this->assertTrue(
            $utilityLink->canPublish(),
            'Precondition: a UtilityLink delegates canPublish() to SiteConfig::canEdit().'
        );

        $logger = new TemplateDataExtensionTestSpyLogger();
        Injector::inst()->registerService($logger, LoggerInterface::class);

        $siteConfig->Title = 'Updated Site Name';
        $siteConfig->write();

        $this->assertTrue(
            $utilityLink->isPublished(),
            'Saving Site Settings must publish its own utility links - the gate delegates to the same right.'
        );
        $this->assertSame([], array_values(array_filter(
            $logger->records,
            fn (array $record): bool => str_contains($record['message'], 'Skipped publishing')
        )), 'A record whose permission delegates to the right just exercised must not be skipped.');
    }

    /**
     * A throwing permission hook must not break the SiteConfig save.
     *
     * The canPublish() this fix added is not a read of a field - it dispatches into project code
     * (extendedCan('canPublish') -> an extension's extendCanPublish()/canPublish(), then
     * $owner->canEdit()). Above the try block it would escape publishOwnedRecords() and reproduce
     * the exact failure publishOwnedRecords() and publishOwnedRecord() document as the one thing
     * they exist to avoid: the SiteConfig row committed to the database while the in-memory object
     * still reports itself dirty, with stale cached lookups for the rest of the request. It now
     * sits inside the same guarded region as publishRecursive(), so a hook that fails like a
     * publish is logged like one.
     *
     * ThrowingCanEditSocialLinkStub makes canPublish() throw by the real path, since it falls
     * through to canEdit() for a non-ADMIN member - run as non-ADMIN, or the ADMIN short-circuit
     * would skip canEdit() entirely and the test would prove nothing.
     */
    public function testAThrowingPermissionHookIsLoggedAndDoesNotBreakTheSiteConfigSave(): void
    {
        $this->logInWithPermission('EDIT_SITECONFIG');

        $siteConfig = $this->objFromFixture(SiteConfig::class, 'default');

        $link = ThrowingCanEditSocialLinkStub::create([
            'SocialChannel' => 'instagram',
            'ExternalUrl' => 'https://instagram.example/profile',
            'OwnerID' => $siteConfig->ID,
            'OwnerClass' => SiteConfig::class,
            'OwnerRelation' => 'SocialLinks',
            'ThrowOnCanEdit' => true,
        ]);
        $link->write();

        $this->assertFalse($link->isPublished());

        $logger = new TemplateDataExtensionTestSpyLogger();
        Injector::inst()->registerService($logger, LoggerInterface::class);

        try {
            $siteConfig->Title = 'Updated Site Name';
            $siteConfig->write();
        } catch (\Exception $e) {
            $this->fail(
                'A throwing canPublish()/canEdit() hook must not escape SiteConfig::write(), but it did: '
                . get_class($e) . ': ' . $e->getMessage()
            );
        }

        // The documented invariant, asserted directly rather than inferred from "no exception":
        // once write() has completed the owner must not still report itself dirty.
        $this->assertFalse($siteConfig->isChanged(), 'SiteConfig must not be left dirty after the save.');
        $this->assertFalse($link->isPublished(), 'A record whose permission check blew up must stay in draft.');

        $errorLines = array_values(array_filter(
            $logger->records,
            fn (array $record): bool => $record['level'] === 'error'
                && str_contains($record['message'], 'Failed to publish')
        ));
        $this->assertCount(1, $errorLines, 'The throwing hook must be recorded, not swallowed silently.');
        $this->assertStringContainsString(
            ThrowingCanEditSocialLinkStub::class,
            $errorLines[0]['message'],
            'The failure must name the record whose permission check threw.'
        );
        // Pinned to the exception the stub actually throws, so an unrelated publish failure can't
        // satisfy this test by also logging "Failed to publish" - the two siblings above do this
        // via context['exception'] and this one should too.
        $this->assertArrayHasKey('exception', $errorLines[0]['context']);
        $this->assertInstanceOf(
            \RuntimeException::class,
            $errorLines[0]['context']['exception'],
            'The logged exception must be the one the permission hook threw.'
        );
        $this->assertStringContainsString(
            'Simulated failure from a permission hook',
            $errorLines[0]['context']['exception']->getMessage(),
            'It must be the simulated canEdit() throw, not some other RuntimeException.'
        );
    }

    /**
     * The CLI-with-no-member exemption, proven through the production entry point rather than by
     * calling publishOwnedRecord() directly. This is the one carve-out branch that CAN be driven
     * end-to-end: SiteConfig::write() enforces no permission of its own, so a logged-out write
     * reaches onAfterWrite() exactly as a deploy script's would, and PHPUnit is already a CLI
     * process. A reflection-only version of this could not prove that: hoisting the check out of
     * publishOwnedRecord(), or short-circuiting it earlier in onAfterWrite(), leaves a test that
     * invokes publishOwnedRecord() directly still green.
     *
     * Not a discriminator for #187 itself: pre-fix code publishes here too. Its job is to pin the
     * exemption, so that a future tightening of the gate which forgets it fails something.
     * testOwnedRecordIsNotPublishedOnAnUnauthenticatedWebRequest is the mirror image - same
     * logged-out state, non-CLI, and must be denied - so the pair is what pins the CLI half of
     * the condition specifically.
     */
    public function testOwnedRecordPublishesThroughWriteWhenLoggedOutOnCli(): void
    {
        $this->logInWithPermission('ADMIN');

        $siteConfig = $this->objFromFixture(SiteConfig::class, 'default');

        $socialLink = SocialLink::create([
            'SocialChannel' => 'facebook',
            'ExternalUrl' => 'https://facebook.example/profile',
            'OwnerID' => $siteConfig->ID,
            'OwnerClass' => SiteConfig::class,
            'OwnerRelation' => 'SocialLinks',
        ]);
        $socialLink->write();

        $this->assertFalse($socialLink->isPublished());

        $this->logOut();
        $this->assertNull(Security::getCurrentUser(), 'Precondition: no current member.');
        $this->assertTrue(Director::is_cli(), 'Precondition: running on the CLI sapi.');

        // With no member, SocialLink's own Social_CRUD/canEdit() resolves canPublish() to false,
        // so it is the null-member carve-out that lets this through - not any permission held by
        // anyone. Without this the publish below would prove nothing about the carve-out.
        $this->assertFalse(
            $socialLink->canPublish(),
            'Precondition: canPublish() resolves false with no member, so it is the carve-out '
            . 'that lets this record through.'
        );

        $logger = new TemplateDataExtensionTestSpyLogger();
        Injector::inst()->registerService($logger, LoggerInterface::class);

        // Mutated so write() takes onAfterWrite(), the production hook, end to end.
        $siteConfig->Title = 'Updated Site Name';
        $siteConfig->write();

        // Re-read the persisted row rather than trusting the object in hand.
        $this->assertSame(
            'Updated Site Name',
            SiteConfig::get()->byID($siteConfig->ID)->Title,
            'The logged-out SiteConfig save must succeed.'
        );
        $this->assertTrue(
            $socialLink->isPublished(),
            'A CLI write with no logged-in member must publish - the exemption that keeps #174 working.'
        );
        $this->assertSame([], array_values(array_filter(
            $logger->records,
            fn (array $record): bool => str_contains($record['message'], 'Skipped publishing')
        )), 'Nothing may be skipped in the exempt context.');
    }

    /**
     * #231: the CLI-with-no-member carve-out is deprecated in 8.1.0 and removed in 9.0.0 (#206).
     * A publish that goes ahead only because of it still happens, and now leaves a warning naming
     * the record, so a deploy script or task that relies on it can be found before 9.0.0.
     *
     * Same logged-out CLI write as testOwnedRecordPublishesThroughWriteWhenLoggedOutOnCli(), run
     * inside Deprecation::withSuppressedNotice() so the Deprecation::notice() raised beside the
     * warning cannot surface as a test error when SS_DEPRECATION_ENABLED is set. The warning is
     * asserted on its own: it must be logged whether or not deprecation notices are enabled.
     */
    public function testCliPublishWithNoMemberLogsTheDeprecatedCarveOut(): void
    {
        $this->logInWithPermission('ADMIN');

        $siteConfig = $this->objFromFixture(SiteConfig::class, 'default');

        $socialLink = SocialLink::create([
            'SocialChannel' => 'facebook',
            'ExternalUrl' => 'https://facebook.example/profile',
            'OwnerID' => $siteConfig->ID,
            'OwnerClass' => SiteConfig::class,
            'OwnerRelation' => 'SocialLinks',
        ]);
        $socialLink->write();

        $this->logOut();
        $this->assertNull(Security::getCurrentUser(), 'Precondition: no current member.');
        $this->assertTrue(Director::is_cli(), 'Precondition: running on the CLI sapi.');
        $this->assertFalse(
            $socialLink->canPublish(),
            'Precondition: canPublish() resolves false with no member, so only the carve-out '
            . 'lets this record through.'
        );

        $logger = new TemplateDataExtensionTestSpyLogger();
        Injector::inst()->registerService($logger, LoggerInterface::class);

        Deprecation::withSuppressedNotice(function () use ($siteConfig): void {
            $siteConfig->Title = 'Updated Site Name';
            $siteConfig->write();
        });

        $this->assertTrue(
            $socialLink->isPublished(),
            'No behaviour change in 8.1.0: the carve-out still publishes.'
        );

        $carveOutLines = array_values(array_filter(
            $logger->records,
            fn (array $record): bool => $record['level'] === 'warning'
                && str_contains($record['message'], 'Member::actAs()')
        ));
        $this->assertCount(1, $carveOutLines, 'The carve-out publish must be logged once.');
        $this->assertStringContainsString(
            sprintf('%s #%d', SocialLink::class, $socialLink->ID),
            $carveOutLines[0]['message'],
            'The warning must name the record that was published through the carve-out.'
        );
    }

    /**
     * #231: the carve-out report is new logging on a path that logged nothing before 8.1.0. A
     * logger that cannot write (for example a file handler the CLI user cannot open) must not
     * turn a working CLI write into an exception: the write completes and the record publishes.
     */
    public function testABrokenLoggerDoesNotBreakTheCliCarveOutWrite(): void
    {
        $this->logInWithPermission('ADMIN');

        $siteConfig = $this->objFromFixture(SiteConfig::class, 'default');

        $socialLink = SocialLink::create([
            'SocialChannel' => 'facebook',
            'ExternalUrl' => 'https://facebook.example/profile',
            'OwnerID' => $siteConfig->ID,
            'OwnerClass' => SiteConfig::class,
            'OwnerRelation' => 'SocialLinks',
        ]);
        $socialLink->write();

        $this->logOut();
        $this->assertTrue(Director::is_cli(), 'Precondition: running on the CLI sapi.');

        $brokenLogger = new class extends AbstractLogger {
            public function log($level, $message, array $context = []): void
            {
                throw new \UnexpectedValueException('The stream or file could not be opened');
            }
        };
        Injector::inst()->registerService($brokenLogger, LoggerInterface::class);

        Deprecation::withSuppressedNotice(function () use ($siteConfig): void {
            $siteConfig->Title = 'Updated Site Name';
            $siteConfig->write();
        });

        $this->assertTrue(
            $socialLink->isPublished(),
            'The carve-out still publishes when the logger cannot write.'
        );
    }

    /**
     * #231: the carve-out report asks canPublish(null), which the carve-out path never asked
     * before 8.1.0. A permission hook that throws there, an \Exception or a PHP \Error alike, must
     * not change the outcome: the record still publishes, nothing escapes the write, and the
     * warning carries what was thrown instead of claiming canPublish() denied it.
     */
    public function testAThrowingCanPublishOnTheCliCarveOutStillPublishesAndIsReported(): void
    {
        $this->logInWithPermission('ADMIN');

        $siteConfig = $this->objFromFixture(SiteConfig::class, 'default');

        $links = [];
        $cases = ['ThrowOnCanEdit' => \RuntimeException::class, 'ThrowErrorOnCanEdit' => \TypeError::class];
        foreach ($cases as $flag => $thrown) {
            $link = ThrowingCanEditSocialLinkStub::create([
                'SocialChannel' => 'instagram',
                'ExternalUrl' => 'https://instagram.example/' . $flag,
                'OwnerID' => $siteConfig->ID,
                'OwnerClass' => SiteConfig::class,
                'OwnerRelation' => 'SocialLinks',
                $flag => true,
            ]);
            $link->write();
            $links[$thrown] = $link;
        }

        $this->logOut();
        $this->assertTrue(Director::is_cli(), 'Precondition: running on the CLI sapi.');

        $logger = new TemplateDataExtensionTestSpyLogger();
        Injector::inst()->registerService($logger, LoggerInterface::class);

        Deprecation::withSuppressedNotice(function () use ($siteConfig): void {
            $siteConfig->Title = 'Updated Site Name';
            $siteConfig->write();
        });

        $this->assertSame([], array_values(array_filter(
            $logger->records,
            fn (array $record): bool => $record['level'] === 'error'
        )), 'A throwing probe must not be logged as a failed publish.');

        foreach ($links as $thrown => $link) {
            $this->assertTrue($link->isPublished(), "A {$thrown} from canPublish() must not stop the publish.");

            $lines = array_values(array_filter(
                $logger->records,
                fn (array $record): bool => $record['level'] === 'warning'
                    && str_contains($record['message'], sprintf('#%d owned by', $link->ID))
                    && str_contains($record['message'], 'Member::actAs()')
            ));
            $this->assertCount(1, $lines, "The {$thrown} case must be reported once.");
            $this->assertStringContainsString('canPublish() threw', $lines[0]['message']);
            $this->assertInstanceOf($thrown, $lines[0]['context']['exception'] ?? null);
        }
    }

    /**
     * Pin for #195: silverstripe/assets applies FileLinkTracking to every DataObject, and that
     * extension contributes both `FileTracking` to $owns and the matching many_many. The publish
     * cascade this module uses walks findOwned() - the same traversal core's own
     * RecursivePublishableHandler walks on a CMS save - so it traverses FileTracking, and a draft
     * File attached there goes live with the Settings save.
     *
     * The behaviour is pinned, not restricted: narrowing this trait's traversal could not stop a
     * CMS save from publishing FileTracking files anyway, because core publishes the owned
     * relations itself after every CMS save. See docs/en/index.md, "What a Site Settings save
     * publishes".
     */
    public function testFileTrackingFilesPublishOnSiteConfigWrite(): void
    {
        $siteConfig = $this->objFromFixture(SiteConfig::class, 'default');

        $file = File::create();
        $file->Name = 'embedded-file.png';
        $file->setFromString(base64_decode(self::PNG_RED), 'embedded-file.png');
        $file->write();
        $this->assertFalse($file->isPublished(), 'A newly created File starts in draft.');

        $siteConfig->FileTracking()->add($file);
        $this->assertSame(1, $siteConfig->FileTracking()->count());

        // Mutated so write() takes onAfterWrite(), the production hook, end to end.
        $siteConfig->Title = 'FileTracking site name';
        $siteConfig->write();

        $this->assertTrue(
            $file->isPublished(),
            'Saving Site Settings publishes a File held in the SiteConfig\'s FileTracking relation.'
        );
        $this->assertNotNull(
            Versioned::get_by_stage(File::class, Versioned::LIVE)->byID($file->ID),
            'A live row must exist for the File, not just an isPublished() answer.'
        );
    }

    /**
     * Pin for #195: on Silverstripe CMS 6.3+ Files > Edit image saves the edited file as a new
     * draft version of the same File record. The next Site Settings save publishes that draft,
     * because the Logo is an owned relation of the SiteConfig and the cascade walks it. This is
     * the behaviour the 6.3 release notes describe as "the live site keeps the old image until
     * you publish", so it is documented in docs/en/index.md alongside this pin.
     */
    public function testDraftEditOfAPublishedLogoGoesLiveOnSiteConfigWrite(): void
    {
        $siteConfig = $this->objFromFixture(SiteConfig::class, 'default');

        $logo = Image::create();
        $logo->Name = 'logo-edit.png';
        $logo->setFromString(base64_decode(self::PNG_RED), 'logo-edit.png');
        $logo->write();
        $siteConfig->LogoID = $logo->ID;
        $siteConfig->Title = 'Edited logo site name';
        $siteConfig->write();

        $originalHash = $logo->FileHash;
        $this->assertNotEmpty($originalHash, 'Storing content must populate the draft FileHash.');

        // Files > Edit image: a new draft version of the same File record, not a new record.
        $imagesBeforeEdit = Image::get()->count();
        $logo->setFromString(base64_decode(self::PNG_BLUE), 'logo-edit.png');
        $logo->write();
        $this->assertSame(
            $imagesBeforeEdit,
            Image::get()->count(),
            'An edited logo is a new version of the same File record, not a second record.'
        );

        $editedHash = $logo->FileHash;
        $liveLogo = Versioned::get_by_stage(Image::class, Versioned::LIVE)->byID($logo->ID);
        $this->assertNotNull($liveLogo, 'The logo was published by the first Settings save.');
        $this->assertNotSame(
            $editedHash,
            $liveLogo->FileHash,
            'A draft edit of a published logo must not reach Live before the next Settings save.'
        );
        $this->assertSame(
            $originalHash,
            $liveLogo->FileHash,
            'Live still holds the bytes the first Settings save published.'
        );

        // The next Settings save. Mutated so write() takes onAfterWrite().
        $siteConfig->Title = 'Edited logo site name again';
        $siteConfig->write();

        $liveLogo = Versioned::get_by_stage(Image::class, Versioned::LIVE)->byID($logo->ID);
        $this->assertNotNull($liveLogo);
        $this->assertSame(
            $editedHash,
            $liveLogo->FileHash,
            'Saving Site Settings publishes the draft edit of the logo: the new bytes go live.'
        );
    }

    /**
     * #229: a footer link edited only in the link modal goes live on the next Site Settings save.
     *
     * LinkFieldController::save() writes a has_many Link alone, so nothing writes the group and
     * the group's own publish hook never runs. The Settings save is what remains: core's
     * RecursivePublishableHandler::onAfterSave() calls publishRecursive() on SiteConfig after it,
     * and that walk reaches the link only through SiteConfig > NavigationColumns >
     * NavigationGroups > NavigationLinks, every step an $owns entry. A plain write() from code
     * does not reach it: the trait publishes one level of $owns and skips the unversioned columns.
     */
    public function testSettingsSavePublishesFooterLinkEditedOnlyInModal(): void
    {
        $siteConfig = $this->objFromFixture(SiteConfig::class, 'default');

        $column = NavigationColumn::create(['Title' => 'Footer Column', 'ConfigID' => $siteConfig->ID]);
        $column->write();

        $group = NavigationGroup::create(['Title' => 'Footer Group', 'NavigationColumnID' => $column->ID]);
        $group->write();

        // Written after the group, and the group is not written again: what the link modal does.
        $link = ExternalLink::create([
            'LinkText' => 'Modal-only footer link',
            'ExternalUrl' => 'https://example.test/modal-only',
            'OwnerID' => $group->ID,
            'OwnerClass' => NavigationGroup::class,
            'OwnerRelation' => 'NavigationLinks',
        ]);
        $link->write();

        $this->assertFalse($link->isPublished(), 'Precondition: the link is draft only.');

        $siteConfig->write();

        $this->assertFalse(
            $link->isPublished(),
            'A SiteConfig write() from code publishes one level of $owns and does not reach footer links.'
        );

        // What LeftAndMain::save() does after the write: RecursivePublishableHandler::onAfterSave()
        // calls publishRecursive() on the unversioned SiteConfig.
        (new SiteConfigLeftAndMain())->extend('onAfterSave', $siteConfig);

        $this->assertTrue($link->isPublished(), 'The Settings save publishes the modal-only footer link.');
    }

    /**
     * Owning NavigationColumns does not make duplicate() copy them. RecursivePublishable's
     * onBeforeDuplicate() falls back to $owns when cascade_duplicates is empty, so the extension
     * pins cascade_duplicates to what that fallback produced before: social and utility links
     * (and FileTracking) are still copied, columns are not.
     */
    public function testDuplicatingSiteConfigCopiesItsLinksButNotItsColumns(): void
    {
        $siteConfig = $this->objFromFixture(SiteConfig::class, 'default');

        $column = NavigationColumn::create(['Title' => 'Footer Column', 'ConfigID' => $siteConfig->ID]);
        $column->write();

        SocialLink::create([
            'LinkText' => 'Duplicated social link',
            'SocialChannel' => 'facebook',
            'ExternalUrl' => 'https://example.test/social',
            'OwnerID' => $siteConfig->ID,
            'OwnerClass' => SiteConfig::class,
            'OwnerRelation' => 'SocialLinks',
        ])->write();

        $socialCount = $siteConfig->SocialLinks()->count();
        $this->assertGreaterThan(0, $socialCount, 'Precondition: the SiteConfig has social links.');
        $columnCount = NavigationColumn::get()->count();

        $clone = $siteConfig->duplicate();

        $this->assertSame(0, $clone->NavigationColumns()->count(), 'The clone has no columns.');
        $this->assertSame($columnCount, NavigationColumn::get()->count(), 'No column was copied.');
        $this->assertSame($socialCount, $clone->SocialLinks()->count(), 'Social links are copied, as before.');
        $this->assertEqualsCanonicalizing(
            ['FileTracking', 'SocialLinks', 'UtilityLinks'],
            $siteConfig->config()->get('cascade_duplicates')
        );
    }
}
