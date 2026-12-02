<?php

use App\Data\EditConflict;
use App\Data\Entries\EntryEngine;
use App\Data\Entries\EntryRepair;
use App\Data\Entries\EntryStatus;
use App\Data\Entries\EntryWriter;
use App\Libraries\Upgrade\Payload;
use App\Modules\Slots;
use App\Modules\Slots\EntryBeforeSave;
use App\Data\Entries\StarDustEntries;
use App\Data\ModelStore;
use App\Data\NamedLock;
use App\Data\Webhooks\Dispatcher;
use App\Data\Webhooks\Signature;
use App\Data\WriteVersions;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Config as DatabaseConfig;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Services;
use Psr\Log\NullLogger;
use StarDust\Config\Config as StarDustConfig;
use StarDust\StarDust;

/**
 * Proves that a write which dies at step 2, when StarDust is called, leaves HyperCMS rows that
 * `hyper:repair` can finish, and that the write versions only rise once StarDust has the change.
 *
 * It builds its own throwaway database on the server named by the `database.default.*` settings, runs the
 * migrations and StarDust's bootstrap there, and drops it afterwards, so no real data is touched. The test is
 * skipped when that server cannot be reached.
 *
 * @internal
 */
final class EntryWriteStepsTest extends CIUnitTestCase
{
    private static string $name = '';

    /** @var array<string, mixed> */
    private static array $server = [];

    private static ?BaseConnection $conn = null;

    private static ?StarDust $stardust = null;

    private FlakyEntries $engine;

    private EntryWriter $writer;

    private EntryRepair $repair;

    private int $modelId;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $server = config('Database')->default;
        if (($server['DBDriver'] ?? '') !== 'MySQLi' || ($server['username'] ?? '') === '') {
            self::markTestSkipped('The database.default.* settings do not name a MySQL server.');
        }
        self::$server = $server;
        self::$name   = 'hyper_unit_' . getmypid() . '_' . bin2hex(random_bytes(3));

        try {
            $admin = new mysqli($server['hostname'], $server['username'], (string) $server['password'], '', (int) ($server['port'] ?? 3306));
            $admin->query('CREATE DATABASE `' . self::$name . '` CHARACTER SET utf8mb4');
            $admin->close();
        } catch (Throwable $e) {
            self::markTestSkipped('The MySQL server is not reachable. ' . $e->getMessage());
        }

        self::$conn = DatabaseConfig::connect(array_merge($server, ['database' => self::$name, 'DBPrefix' => '', 'DBDebug' => true]), false);
        $forge    = DatabaseConfig::forge(self::$conn);
        $files = glob(APPPATH . 'Database/Migrations/*.php');
        sort($files);
        foreach ($files as $file) {
            // The file names start with a date, so Composer cannot find the classes by name.
            require_once $file;
            $class = 'App\\Database\\Migrations\\' . substr(basename($file, '.php'), strpos(basename($file), '_') + 1);
            (new $class($forge))->up();
        }

        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . self::$name;
        mkdir($dir . DIRECTORY_SEPARATOR . 'pid', 0775, true);
        mkdir($dir . DIRECTORY_SEPARATOR . 'artifacts', 0775, true);
        self::$stardust = new StarDust(new StarDustConfig(
            pdo: new PDO(
                sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $server['hostname'], (int) ($server['port'] ?? 3306), self::$name),
                $server['username'],
                (string) $server['password'],
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false],
            ),
            logger: new NullLogger(),
            artifactDir: $dir . DIRECTORY_SEPARATOR . 'artifacts',
            pidFileDir: $dir . DIRECTORY_SEPARATOR . 'pid',
            tablePrefix: 'sd_',
        ));
        self::$stardust->bootstrap();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$name !== '') {
            self::$stardust = null;
            self::$conn?->close();
            self::$conn = null;

            $admin = new mysqli(self::$server['hostname'], self::$server['username'], (string) self::$server['password'], '', (int) (self::$server['port'] ?? 3306));
            $admin->query('DROP DATABASE IF EXISTS `' . self::$name . '`');
            $admin->close();

            $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . self::$name;
            @rmdir($dir . DIRECTORY_SEPARATOR . 'pid');
            @rmdir($dir . DIRECTORY_SEPARATOR . 'artifacts');
            @rmdir($dir);
        }

        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();

        $tenant       = (int) config('HyperEngine')->tenantId;
        $this->engine = new FlakyEntries(new StarDustEntries(self::$stardust, $tenant));

        $versions     = new WriteVersions(self::$conn);
        $locks        = new NamedLock(self::$conn, 1);
        $models       = new ModelStore(self::$conn, self::$stardust, $versions, $locks);
        $this->writer = new EntryWriter(self::$conn, $this->engine, $versions, $locks, $models);
        $this->repair = new EntryRepair(self::$conn, new EntryWriter(self::$conn, new StarDustEntries(self::$stardust, $tenant), $versions, $locks, $models), $models, $locks);

        // A test that listens makes its own webhook, so no other test's changes are heard.
        self::$conn->query('DELETE FROM hyper_webhook_deliveries');
        self::$conn->query('DELETE FROM hyper_webhooks');

        // Every test gets a model of its own, so StarDust's model names never clash.
        $this->modelId = $models->create(['name' => 'Article', 'fields' => '[{"id":"title","type":"text"},{"id":"body","type":"textarea"}]'], 1);
    }

    public function testAModuleCanChangeTheValuesOfACreateAndAnUpdateBeforeTheyAreWritten(): void
    {
        $slots   = new Slots();
        $modelId = $this->modelId;
        $slots->on(Slots::ENTRY_BEFORE_SAVE, static function (EntryBeforeSave $save) use ($modelId): void {
            if ($save->modelId === $modelId) {
                $save->set('body', strtoupper((string) $save->get('body')));
                $save->set('missing', 'x');
            }
        });
        Services::injectMock('slots', $slots);

        try {
            $id = $this->writer->create(['model_id' => $this->modelId, 'fields' => '{"title":"Hello","body":"World"}'], 1);
            $this->assertEquals(json_decode('{"title":"Hello","body":"WORLD"}', true), $this->live($id), 'A create is changed.');

            $this->writer->update($id, ['fields' => '{"title":"Hello","body":"again"}'], 1);
            $this->assertEquals(json_decode('{"title":"Hello","body":"AGAIN"}', true), $this->live($id), 'An update is changed, and a field the save lacks is not added.');

            // The control. With no filler for the model, the text is written as it came.
            $other = new Slots();
            Services::injectMock('slots', $other);
            $this->writer->update($id, ['fields' => '{"title":"Hello","body":"plain"}'], 1);
            $this->assertEquals(json_decode('{"title":"Hello","body":"plain"}', true), $this->live($id));
        } finally {
            Services::resetSingle('slots');
        }
    }

    public function testCreateThatFailsAtStepTwoLeavesAHiddenEntryThatRepairWritesToStarDust(): void
    {
        $before = $this->version();
        $this->engine->failing['write'] = 'before';

        try {
            $this->writer->create(['model_id' => $this->modelId, 'fields' => '{"title":"Hello","body":"World"}'], 1);
            $this->fail('The create should have failed.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('engine down', $e->getMessage());
        }

        $entry = self::$conn->table('hyper_entries')->where('model_id', $this->modelId)->get()->getRowArray();
        $this->assertNotNull($entry, 'Step 1 wrote the entry.');
        $this->assertNull($entry['sd_entry_id'], 'A live row with no StarDust id is a create in progress.');
        $this->assertSame('{"title":"Hello","body":"World"}', $this->revisionText($entry['current_revision_id']), 'The payload waits in its version.');
        $this->assertSame($before, $this->version(), 'The write versions rise only after StarDust has the change.');

        $report = $this->repair->run(0);

        $this->assertSame(1, $report['rewritten']);
        $this->assertSame([], $report['failed']);
        $entry = $this->entry((int) $entry['id']);
        $this->assertNotNull($entry['sd_entry_id']);
        $this->assertNull($this->revisionText($entry['current_revision_id']), 'The version stops holding a copy.');
        $this->assertEquals(['title' => 'Hello', 'body' => 'World'], self::$stardust->get(1, (int) $entry['sd_entry_id'])?->fields);
        $this->assertSame($before + 1, $this->version());
    }

    public function testUpdateThatFailsAtStepTwoKeepsTheOldPayloadInStarDustUntilRepair(): void
    {
        $id     = $this->writer->create(['model_id' => $this->modelId, 'fields' => '{"title":"One"}'], 1);
        $before = $this->version();
        $this->engine->failing['update'] = 'before';

        try {
            $this->writer->update($id, ['fields' => '{"title":"Two"}'], 2);
            $this->fail('The update should have failed.');
        } catch (RuntimeException) {
        }

        $entry = $this->entry($id);
        $this->assertSame(['title' => 'One'], self::$stardust->get(1, (int) $entry['sd_entry_id'])?->fields, 'StarDust was not reached.');
        $this->assertSame('{"title":"Two"}', $this->revisionText($entry['current_revision_id']), 'The new payload waits in the newest version.');
        $older = self::$conn->table('hyper_entry_revisions')->where('entry_id', $id)->where('id !=', $entry['current_revision_id'])->get()->getRowArray();
        $this->assertSame('{"title":"One"}', $older['fields'], 'The live payload was copied into the version it belonged to.');
        $this->assertSame($before, $this->version());

        $report = $this->repair->run(0);

        $this->assertSame(1, $report['rewritten']);
        $this->assertSame(['title' => 'Two'], self::$stardust->get(1, (int) $entry['sd_entry_id'])?->fields);
        $this->assertNull($this->revisionText($entry['current_revision_id']));
        $this->assertSame($before + 1, $this->version());
    }

    public function testUpdateThatDiesAfterStarDustHasThePayloadIsOnlyCleared(): void
    {
        $id = $this->writer->create(['model_id' => $this->modelId, 'fields' => '{"title":"One"}'], 1);
        $this->engine->failing['update'] = 'after';

        try {
            $this->writer->update($id, ['fields' => '{"title":"Two"}'], 2);
            $this->fail('The update should have failed.');
        } catch (RuntimeException) {
        }

        $entry = $this->entry($id);
        $this->assertSame(['title' => 'Two'], self::$stardust->get(1, (int) $entry['sd_entry_id'])?->fields);
        $this->assertSame('{"title":"Two"}', $this->revisionText($entry['current_revision_id']));

        $report = $this->repair->run(0);

        $this->assertSame(1, $report['cleared']);
        $this->assertSame(0, $report['rewritten']);
        $this->assertNull($this->revisionText($entry['current_revision_id']));
    }

    public function testTrashThatFailsAtStepTwoLeavesAStarDustRowThatRepairDeletes(): void
    {
        $id     = $this->writer->create(['model_id' => $this->modelId, 'fields' => '{"title":"Gone soon"}'], 1);
        $sdId   = (int) $this->entry($id)['sd_entry_id'];
        $before = $this->version();
        $this->engine->failing['delete'] = 'before';

        try {
            $this->writer->trash([$id], 3);
            $this->fail('The trash should have failed.');
        } catch (RuntimeException) {
        }

        $entry = $this->entry($id);
        $this->assertNotNull($entry['deleted_at'], 'Step 1 trashed the entry.');
        $this->assertSame('{"title":"Gone soon"}', $this->revisionText($entry['current_revision_id']), 'The live payload was copied out for the trash view.');
        $this->assertNotNull(self::$stardust->get(1, $sdId), 'StarDust still has it.');
        $this->assertSame($before, $this->version());

        $report = $this->repair->run(0);

        $this->assertSame(1, $report['deleted']);
        $this->assertNull(self::$stardust->get(1, $sdId));
        $this->assertNull($this->entry($id)['sd_entry_id']);
        $this->assertSame('{"title":"Gone soon"}', $this->revisionText($entry['current_revision_id']), 'The snapshot stays for a restore.');
        $this->assertSame($before + 1, $this->version());
    }

    public function testRestoreThatFailsAtStepTwoLeavesAHiddenEntryThatRepairWritesToStarDust(): void
    {
        $id = $this->writer->create(['model_id' => $this->modelId, 'fields' => '{"title":"Back soon"}'], 1);
        $this->writer->trash([$id], 3);
        $before = $this->version();
        $this->engine->failing['write'] = 'before';

        try {
            $this->writer->restore([$id]);
            $this->fail('The restore should have failed.');
        } catch (RuntimeException) {
        }

        $entry = $this->entry($id);
        $this->assertNull($entry['deleted_at'], 'Step 1 made the entry live.');
        $this->assertNull($entry['sd_entry_id'], 'It has no StarDust id until step 3.');
        $this->assertSame('{"title":"Back soon"}', $this->revisionText($entry['current_revision_id']), 'The snapshot is still there.');
        $this->assertSame($before, $this->version());

        $report = $this->repair->run(0);

        $this->assertSame(1, $report['rewritten']);
        $entry = $this->entry($id);
        $this->assertSame(['title' => 'Back soon'], self::$stardust->get(1, (int) $entry['sd_entry_id'])?->fields);
        $this->assertNull($this->revisionText($entry['current_revision_id']));
        $this->assertSame($before + 1, $this->version());
    }

    public function testRepairLeavesARowAloneWhenASaveHoldsItsLock(): void
    {
        $this->engine->failing['write'] = 'before';

        try {
            $this->writer->create(['model_id' => $this->modelId, 'fields' => '{"title":"Busy"}'], 1);
        } catch (RuntimeException) {
        }
        $id = (int) self::$conn->table('hyper_entries')->where('model_id', $this->modelId)->get()->getRow()->id;

        $other = new mysqli(self::$server['hostname'], self::$server['username'], (string) self::$server['password'], self::$name, (int) (self::$server['port'] ?? 3306));
        // The lock name carries a code of the database and the prefix, as `NamedLock` makes it.
        $scoped = 'hc.' . substr(md5(self::$conn->getDatabase() . '|' . self::$conn->getPrefix()), 0, 10) . '.' . NamedLock::forEntry($id);
        $other->query("SELECT GET_LOCK('" . $scoped . "', 5)");

        try {
            $report = $this->repair->run(0);
        } finally {
            $other->close();
        }

        $this->assertSame(1, $report['busy']);
        $this->assertSame(0, $report['rewritten']);
        $this->assertNull($this->entry($id)['sd_entry_id']);

        $this->assertSame(1, $this->repair->run(0)['rewritten'], 'Once the save is gone the next run finishes it.');
    }

    public function testRepairRegistersAModelStarDustDoesNotKnow(): void
    {
        self::$conn->table('hyper_models')->where('id', $this->modelId)->update(['sd_model_id' => null]);

        $report = $this->repair->run(0);

        $this->assertGreaterThanOrEqual(1, $report['registered']);
        $this->assertNotNull(self::$conn->table('hyper_models')->where('id', $this->modelId)->get()->getRow()->sd_model_id);
    }

    public function testTheOlderListFormatIsStoredAsAnObjectAndRevisionsAreKept(): void
    {
        $id = $this->writer->create(['model_id' => $this->modelId, 'fields' => '[{"id":"title","value":"List"},{"id":"body","value":"Format"}]'], 1);

        $this->assertEquals(['title' => 'List', 'body' => 'Format'], self::$stardust->get(1, (int) $this->entry($id)['sd_entry_id'])?->fields);

        $this->writer->update($id, ['fields' => '{"title":"Object"}'], 1);
        $this->writer->update($id, [], 1);

        $this->assertSame([], self::$stardust->get(1, (int) $this->entry($id)['sd_entry_id'])?->fields, 'A blank save is an empty payload.');
        $this->assertSame(3, self::$conn->table('hyper_entry_revisions')->where('entry_id', $id)->countAllResults());
        $this->assertSame(2, $this->writer->clearHistory($id));
        $this->assertSame(1, self::$conn->table('hyper_entry_revisions')->where('entry_id', $id)->countAllResults());
    }

    public function testASaveFromAnOlderVersionIsRefusedAndWritesNothing(): void
    {
        // The refusal names who saved, and the account tables are Shield's, which this database does not have.
        self::$conn->query('CREATE TABLE users (id INT PRIMARY KEY, username VARCHAR(30))');
        self::$conn->query("INSERT INTO users VALUES (2, 'second')");

        $id    = $this->writer->create(['model_id' => $this->modelId, 'fields' => '{"title":"One"}'], 1);
        $first = (int) $this->entry($id)['current_revision_id'];

        $this->writer->update($id, ['fields' => '{"title":"Two"}'], 2, $first);
        $second = (int) $this->entry($id)['current_revision_id'];
        $before = $this->version();

        try {
            $this->writer->update($id, ['fields' => '{"title":"Late"}'], 3, $first);
            $this->fail('The late save should have been refused.');
        } catch (EditConflict $e) {
            $this->assertSame($second, $e->revisionId());
            $this->assertSame('second', $e->editor());
            $this->assertNotNull($e->savedAt());
        }

        $entry = $this->entry($id);
        $this->assertSame($second, (int) $entry['current_revision_id']);
        $this->assertSame(2, (int) $entry['editor_id']);
        $this->assertSame(2, self::$conn->table('hyper_entry_revisions')->where('entry_id', $id)->countAllResults());
        $this->assertSame(['title' => 'Two'], self::$stardust->get(1, (int) $entry['sd_entry_id'])?->fields);
        $this->assertSame($before, $this->version());

        // A save that names no version goes through, as every caller but the entry form does.
        $this->writer->update($id, ['fields' => '{"title":"Three"}'], 3);
        $this->assertSame(['title' => 'Three'], self::$stardust->get(1, (int) $this->entry($id)['sd_entry_id'])?->fields);
    }

    public function testTheTrashIsDeletedForOneModelOrForChosenEntriesOnly(): void
    {
        $other  = (new ModelStore(self::$conn, self::$stardust, new WriteVersions(self::$conn), new NamedLock(self::$conn, 1)))
            ->create(['name' => 'Note ' . $this->modelId, 'fields' => '[{"id":"title","type":"text"}]'], 1);
        $make   = fn (int $model): int => $this->writer->create(['model_id' => $model, 'fields' => '{"title":"x"}'], 1);
        $mine   = [$make($this->modelId), $make($this->modelId), $make($this->modelId)];
        $theirs = [$make($other), $make($other)];
        $live   = $make($other);
        $this->writer->trash([...$mine, ...$theirs], 1);

        $this->writer->emptyTrash($this->modelId);

        $this->assertSame(0, $this->rows($mine));
        $this->assertSame(0, self::$conn->table('hyper_entry_revisions')->whereIn('entry_id', $mine)->countAllResults());
        $this->assertSame(2, $this->rows($theirs));

        // A live entry that is named is left alone.
        $this->writer->purge([$theirs[0], $live]);

        $this->assertSame(0, $this->rows([$theirs[0]]));
        $this->assertSame(2, $this->rows([$theirs[1], $live]));
        $this->assertSame(1, self::$conn->table('hyper_entry_revisions')->where('entry_id', $live)->countAllResults());

        $this->writer->emptyTrash();

        $this->assertSame(0, $this->rows($theirs));
        $this->assertSame(1, $this->rows([$live]));
    }

    public function testSavingAModelKeepsAVersionAndLeavesNoTransactionOpen(): void
    {
        $versions = new WriteVersions(self::$conn);
        $models   = new ModelStore(self::$conn, self::$stardust, $versions, new NamedLock(self::$conn, 1));

        $models->update($this->modelId, ['name' => 'Article 2', 'fields' => '[{"id":"title","type":"text"}]'], 1);

        $row = self::$conn->table('hyper_models')->where('id', $this->modelId)->get()->getRowArray();
        $this->assertSame('Article 2', $row['name']);
        $this->assertSame(2, self::$conn->table('hyper_model_revisions')->where('model_id', $this->modelId)->countAllResults());
        $this->assertSame(0, self::$conn->transDepth, 'A save leaves no open transaction behind.');
    }

    public function testFieldIdsThatAreOnlyZeroOneTwoAreRefusedBecauseStarDustWouldStoreAList(): void
    {
        $before = self::$conn->table('hyper_entries')->countAllResults();

        try {
            $this->writer->create(['model_id' => $this->modelId, 'fields' => '{"0":"a","1":"b"}'], 1);
            $this->fail('The fields should have been refused.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('0, 1, 2', $e->getMessage());
        }

        $this->assertSame($before, self::$conn->table('hyper_entries')->countAllResults(), 'Nothing is written for a refused save.');

        // Ids that skip a number or start elsewhere are objects and stay allowed.
        $id = $this->writer->create(['model_id' => $this->modelId, 'fields' => '{"1":"a","2":"b"}'], 1);
        $this->assertEquals(['1' => 'a', '2' => 'b'], self::$stardust->get(1, (int) $this->entry($id)['sd_entry_id'])?->fields);
    }

    /**
     * @return array<string, mixed>
     */
    /**
     * A model that keeps drafts, with its own name so StarDust's model names never clash.
     */
    private function draftModel(): int
    {
        $versions = new WriteVersions(self::$conn);
        $models   = new ModelStore(self::$conn, self::$stardust, $versions, new NamedLock(self::$conn, 1), $this->writer);

        return $models->create(['name' => 'Page', 'fields' => '[{"id":"title","type":"text"}]', 'has_drafts' => true], 1);
    }

    /**
     * @return array<string, mixed>
     */
    private function live(int $id): array
    {
        return self::$stardust->get(1, (int) $this->entry($id)['sd_entry_id'])?->fields ?? [];
    }

    public function testADraftCarriesItsStatusToStarDustAndNoVersionHoldsIt(): void
    {
        $model = $this->draftModel();
        $id    = $this->writer->create(['model_id' => $model, 'fields' => '{"title":"Soon"}', 'status' => 'draft'], 1);
        $entry = $this->entry($id);

        $this->assertSame('draft', $entry['status']);
        $this->assertNull($entry['published_at']);
        $this->assertSame(['title' => 'Soon', 'hyper_status' => 'draft'], $this->live($id));
        $this->assertNull($this->revisionText($entry['current_revision_id']), 'The version holds no copy once StarDust has the payload.');
        $this->assertSame('{"title":"Soon"}', Payload::encode((object) EntryStatus::strip($this->live($id))), 'A snapshot has no status.');
    }

    public function testAnEntryOfAModelThatKeepsDraftsIsPublishedUnlessToldOtherwise(): void
    {
        $id = $this->writer->create(['model_id' => $this->draftModel(), 'fields' => '{"title":"Now"}'], 1);

        $this->assertSame('published', $this->entry($id)['status']);
        $this->assertNotNull($this->entry($id)['published_at']);
        $this->assertSame('published', $this->live($id)['hyper_status']);
    }

    public function testPublishingChangesTheStatusInBothPlacesAndStampsTheDate(): void
    {
        $id = $this->writer->create(['model_id' => $this->draftModel(), 'fields' => '{"title":"Soon"}', 'status' => 'draft'], 1);

        $this->writer->update($id, ['fields' => '{"title":"Soon"}', 'status' => 'published'], 1);
        $entry = $this->entry($id);

        $this->assertSame('published', $entry['status']);
        $this->assertNotNull($entry['published_at']);
        $this->assertSame(['title' => 'Soon', 'hyper_status' => 'published'], $this->live($id));
    }

    public function testASaveThatNamesNoStatusKeepsTheOneTheEntryHas(): void
    {
        $id = $this->writer->create(['model_id' => $this->draftModel(), 'fields' => '{"title":"Soon"}', 'status' => 'draft'], 1);

        $this->writer->update($id, ['fields' => '{"title":"Later"}'], 1);

        $this->assertSame('draft', $this->entry($id)['status']);
        $this->assertSame(['title' => 'Later', 'hyper_status' => 'draft'], $this->live($id));
    }

    public function testUnpublishingKeepsTheDateOfTheLastPublish(): void
    {
        $id = $this->writer->create(['model_id' => $this->draftModel(), 'fields' => '{"title":"A"}'], 1);
        $at = $this->entry($id)['published_at'];

        $this->writer->update($id, ['fields' => '{"title":"A"}', 'status' => 'draft'], 1);

        $this->assertSame('draft', $this->entry($id)['status']);
        $this->assertSame($at, $this->entry($id)['published_at']);
        $this->assertSame('draft', $this->live($id)['hyper_status']);
    }

    public function testAModelThatKeepsNoDraftsIgnoresAStatus(): void
    {
        $id = $this->writer->create(['model_id' => $this->modelId, 'fields' => '{"title":"Plain"}', 'status' => 'draft'], 1);

        $this->assertSame('published', $this->entry($id)['status']);
        $this->assertSame(['title' => 'Plain'], $this->live($id), 'and nothing is added to the payload');
    }

    public function testAStatusThatIsNotOneIsRefusedAndWritesNothing(): void
    {
        $model = $this->draftModel();
        $count = self::$conn->table('hyper_entries')->countAllResults();

        $this->expectException(InvalidArgumentException::class);

        try {
            $this->writer->create(['model_id' => $model, 'fields' => '{"title":"x"}', 'status' => 'archived'], 1);
        } finally {
            $this->assertSame($count, self::$conn->table('hyper_entries')->countAllResults());
        }
    }

    public function testARestoredDraftIsStillADraftInStarDust(): void
    {
        $id = $this->writer->create(['model_id' => $this->draftModel(), 'fields' => '{"title":"Soon"}', 'status' => 'draft'], 1);
        $this->writer->trash([$id], 1);
        $this->writer->restore([$id]);

        $this->assertSame('draft', $this->entry($id)['status']);
        $this->assertSame(['title' => 'Soon', 'hyper_status' => 'draft'], $this->live($id));
    }

    public function testRepairWritesTheStatusAgainForADraft(): void
    {
        $model = $this->draftModel();
        $this->engine->failing['write'] = 'before';

        try {
            $this->writer->create(['model_id' => $model, 'fields' => '{"title":"Soon"}', 'status' => 'draft'], 1);
        } catch (RuntimeException) {
        }
        $id = (int) self::$conn->table('hyper_entries')->where('model_id', $model)->get()->getRow()->id;

        $this->assertSame(1, $this->repair->run(0)['rewritten']);
        $this->assertSame(['title' => 'Soon', 'hyper_status' => 'draft'], $this->live($id));
    }

    public function testRepairFinishesASaveThatChangedOnlyTheStatus(): void
    {
        $id = $this->writer->create(['model_id' => $this->draftModel(), 'fields' => '{"title":"Same"}'], 1);
        $this->engine->failing['update'] = 'before';

        try {
            $this->writer->update($id, ['fields' => '{"title":"Same"}', 'status' => 'draft'], 1);
            $this->fail('The update should have failed.');
        } catch (RuntimeException) {
        }

        $this->assertSame('draft', $this->entry($id)['status'], 'Step 1 wrote the status of the entry.');
        $this->assertSame('published', $this->live($id)['hyper_status'], 'StarDust still holds the old one.');

        $report = $this->repair->run(0);

        $this->assertSame(1, $report['rewritten'], 'The same fields are not enough to clear the save.');
        $this->assertSame(0, $report['cleared']);
        $this->assertSame('draft', $this->live($id)['hyper_status']);
    }

    public function testRepairStillClearsASaveThatDiedAfterStarDustHadItWithTheStatus(): void
    {
        $id = $this->writer->create(['model_id' => $this->draftModel(), 'fields' => '{"title":"Same"}'], 1);
        $this->engine->failing['update'] = 'after';

        try {
            $this->writer->update($id, ['fields' => '{"title":"Same"}', 'status' => 'draft'], 1);
        } catch (RuntimeException) {
        }

        $report = $this->repair->run(0);

        $this->assertSame(1, $report['cleared'], 'control: StarDust has the payload and the status, so nothing is written again');
        $this->assertSame(0, $report['rewritten']);
        $this->assertSame('draft', $this->live($id)['hyper_status']);
    }

    public function testCleaningAModelThatTakesToDraftsGivesEveryEntryItsStatus(): void
    {
        $id = $this->writer->create(['model_id' => $this->modelId, 'fields' => '{"title":"Old"}'], 1);
        $this->assertArrayNotHasKey('hyper_status', $this->live($id));

        self::$conn->table('hyper_models')->where('id', $this->modelId)->update(['has_drafts' => 1]);
        (new ModelStore(self::$conn, self::$stardust, new WriteVersions(self::$conn), new NamedLock(self::$conn, 1), $this->writer))->syncFields($this->modelId);

        $this->assertSame('published', $this->live($id)['hyper_status']);
    }

    public function testEveryChangeToAnEntryIsToldToTheWebhooks(): void
    {
        $this->listen();
        $id = $this->writer->create(['model_id' => $this->modelId, 'fields' => '{"title":"One"}'], 1);
        $this->writer->update($id, ['fields' => '{"title":"Two"}'], 1);
        $this->writer->trash([$id], 1);
        $this->writer->restore([$id]);
        $this->writer->trash([$id], 1);
        $this->writer->purge([$id]);

        $heard = $this->heard();

        $this->assertSame(['entry.created', 'entry.updated', 'entry.trashed', 'entry.restored', 'entry.trashed', 'entry.purged'], array_column($heard, 0));
        foreach ($heard as [, $data]) {
            $this->assertSame(['model' => ['id' => $this->modelId, 'handle' => $data['model']['handle']], 'entry' => ['id' => $id]], $data);
        }
    }

    public function testAChangeThatChangesNothingIsNotTold(): void
    {
        $id = $this->writer->create(['model_id' => $this->modelId, 'fields' => '{"title":"One"}'], 1);
        $this->listen();

        $this->writer->restore([$id]);
        $this->writer->purge([$id]);
        $this->writer->emptyTrash($this->modelId);

        $this->assertSame([], $this->heard());
    }

    public function testASaveThatFailsIsNotTold(): void
    {
        $this->listen();
        $this->engine->failing['write'] = 'before';

        try {
            $this->writer->create(['model_id' => $this->modelId, 'fields' => '{"title":"One"}'], 1);
            $this->fail('The create should have failed.');
        } catch (RuntimeException) {
        }

        $this->assertSame([], $this->heard());
    }

    public function testPublishingAndUnpublishingAreToldBesideTheSave(): void
    {
        $model = $this->draftModel();
        $this->listen();
        $id = $this->writer->create(['model_id' => $model, 'fields' => '{"title":"A"}', 'status' => 'draft'], 1);
        $this->writer->update($id, ['fields' => '{"title":"A"}', 'status' => 'published'], 1);
        $this->writer->update($id, ['fields' => '{"title":"B"}'], 1);
        $this->writer->update($id, ['fields' => '{"title":"B"}', 'status' => 'draft'], 1);
        $this->writer->create(['model_id' => $model, 'fields' => '{"title":"C"}'], 1);

        $this->assertSame([
            'entry.created',
            'entry.updated', 'entry.published',
            'entry.updated',
            'entry.updated', 'entry.unpublished',
            'entry.created', 'entry.published',
        ], array_column($this->heard(), 0));
    }

    public function testAChangeOfSeveralEntriesIsToldOnceForTheirModel(): void
    {
        $ids = [];
        for ($i = 0; $i < 3; $i++) {
            $ids[] = $this->writer->create(['model_id' => $this->modelId, 'fields' => '{"title":"x"}'], 1);
        }
        $this->listen();

        $this->writer->trash($ids, 1);
        $this->writer->emptyTrash($this->modelId);

        $heard = $this->heard();
        $this->assertSame(['entry.trashed', 'trash.emptied'], array_column($heard, 0));
        foreach ($heard as [, $data]) {
            $this->assertSame($ids, array_column($data['entries'], 'id'));
            $this->assertFalse($data['truncated']);
        }
    }

    public function testEveryChangeToAModelIsToldAsASchemaChange(): void
    {
        $models = new ModelStore(self::$conn, self::$stardust, new WriteVersions(self::$conn), new NamedLock(self::$conn, 1), $this->writer);
        $this->listen();

        $id = $models->create(['name' => 'Told ' . $this->modelId, 'fields' => '[{"id":"title","type":"text"}]'], 1);
        $models->update($id, ['name' => 'Told again ' . $this->modelId, 'fields' => '[{"id":"title","type":"text"}]'], 1);
        $models->restore([$id]);
        $models->trash([$id], 1);
        $models->trash([$id], 1);
        $models->restore([$id]);

        $heard = $this->heard();
        $this->assertSame(array_fill(0, 4, 'schema.changed'), array_column($heard, 0), 'made, saved, trashed once and restored once');
        $this->assertSame($id, $heard[0][1]['model']['id']);
        $this->assertNotNull($heard[0][1]['model']['handle']);
    }

    public function testTheDispatcherSendsWhatIsDueAndRetriesAFailure(): void
    {
        $this->listen();
        $this->writer->create(['model_id' => $this->modelId, 'fields' => '{"title":"One"}'], 1);
        $this->writer->create(['model_id' => $this->modelId, 'fields' => '{"title":"Two"}'], 1);

        $answers = [200, 500];
        $seen    = [];
        $send    = function (string $url, array $target, string $body, array $headers) use (&$answers, &$seen): array {
            $seen[] = [json_decode($body, true), $headers];

            return [array_shift($answers), null];
        };
        $check      = static fn (string $url, bool $allowPrivate): array => ['scheme' => 'https', 'host' => 'hooks.example.com', 'port' => 443, 'ip' => '93.184.216.34', 'url' => $url];
        $dispatcher = new Dispatcher(self::$conn, $send, $check);

        $this->assertSame(0, $dispatcher->run(seconds: 0)['sent'], 'with no time nothing is started');
        $this->assertSame(['sent' => 2, 'delivered' => 1, 'retrying' => 1, 'failed' => 0], $dispatcher->run());
        $this->assertSame(0, $dispatcher->run()['sent'], 'the retry is not due yet');

        $this->assertSame('entry.created', $seen[0][0]['event']);
        $timestamp = (int) substr($seen[0][1][4], strlen('X-Hyper-Timestamp: '));
        $this->assertSame('X-Hyper-Signature: ' . Signature::sign('whsec_test', $timestamp, json_encode($seen[0][0], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)), $seen[0][1][5]);

        $rows = self::$conn->table('hyper_webhook_deliveries')->orderBy('id')->get()->getResultArray();
        $this->assertSame(['delivered', 'pending'], array_column($rows, 'status'));
        $this->assertNotNull($rows[1]['next_attempt_at']);
    }

    public function testATestDeliveryThatFailsIsNotTriedAgain(): void
    {
        $this->listen();
        $webhook = (int) self::$conn->table('hyper_webhooks')->get()->getRow()->id;
        $send    = static fn (): array => [500, null];
        $check   = static fn (string $url, bool $allowPrivate): array => ['scheme' => 'https', 'host' => 'hooks.example.com', 'port' => 443, 'ip' => '93.184.216.34', 'url' => $url];

        $delivery = (new Dispatcher(self::$conn, $send, $check))->ping($webhook);

        $this->assertSame('failed', $delivery['status']);
        $this->assertNull($delivery['next_attempt_at']);
    }

    private function listen(): void
    {
        self::$conn->table('hyper_webhooks')->insert([
            'name' => 'Listener', 'url' => 'https://hooks.example.com/in', 'secret' => 'whsec_test', 'events' => null, 'active' => 1, 'created_at' => '2026-12-01 00:00:00',
        ]);
    }

    /**
     * @return list<array{0: string, 1: array<string, mixed>}> The event and the data of every delivery, oldest first.
     */
    private function heard(): array
    {
        return array_map(
            static fn (array $row): array => [$row['event'], json_decode($row['payload'], true)],
            self::$conn->table('hyper_webhook_deliveries')->orderBy('id')->get()->getResultArray()
        );
    }

    private function entry(int $id): array
    {
        return self::$conn->table('hyper_entries')->where('id', $id)->get()->getRowArray();
    }

    /**
     * @param list<int> $ids
     */
    private function rows(array $ids): int
    {
        return self::$conn->table('hyper_entries')->whereIn('id', $ids)->countAllResults();
    }

    private function revisionText(int|string $id): ?string
    {
        return self::$conn->table('hyper_entry_revisions')->where('id', (int) $id)->get()->getRow()->fields;
    }

    /**
     * The write version of the test's model.
     */
    private function version(): int
    {
        return (int) self::$conn->table('hyper_models')->where('id', $this->modelId)->get()->getRow()->write_version;
    }
}

/**
 * An EntryEngine that works until told to fail. `failing['write'] = 'before'` throws instead of calling
 * StarDust, which is a process dying before step 2. `'after'` calls StarDust and then throws, which is a
 * process dying between step 2 and step 3.
 */
final class FlakyEntries implements EntryEngine
{
    /** @var array<string, string> */
    public array $failing = [];

    public function __construct(private readonly EntryEngine $inner)
    {
    }

    public function write(int $sdModelId, array $fields): int
    {
        return $this->through('write', fn (): int => $this->inner->write($sdModelId, $fields));
    }

    public function update(int $sdEntryId, array $fields): void
    {
        $this->through('update', fn () => $this->inner->update($sdEntryId, $fields));
    }

    public function get(int $sdEntryId): ?array
    {
        return $this->through('get', fn (): ?array => $this->inner->get($sdEntryId));
    }

    public function delete(int $sdEntryId): bool
    {
        return $this->through('delete', fn (): bool => $this->inner->delete($sdEntryId));
    }

    private function through(string $call, callable $run): mixed
    {
        if (($this->failing[$call] ?? null) === 'before') {
            throw new RuntimeException("engine down before $call");
        }
        $result = $run();
        if (($this->failing[$call] ?? null) === 'after') {
            throw new RuntimeException("engine down after $call");
        }

        return $result;
    }
}
