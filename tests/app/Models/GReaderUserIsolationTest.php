<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GReaderUserIsolationTest extends TestCase {

	private const TEST_USER_A = 'test_user_a_isolation';
	private const TEST_USER_B = 'test_user_b_isolation';

	private int $feedIdA = 0;
	private int $entryIdA = 0;
	private int $catIdA = 0;
	private int $feedIdB = 0;
	private int $entryIdB = 0;
	private int $catIdB = 0;

	protected function setUp(): void {
		Minz_ModelPdo::clean();
		$this->cleanupTestUsers();
	}

	protected function tearDown(): void {
		Minz_ModelPdo::clean();
		$this->cleanupTestUsers();
	}

	private function cleanupTestUsers(): void {
		foreach ([self::TEST_USER_A, self::TEST_USER_B] as $username) {
			$userDir = USERS_PATH . '/' . $username;
			if (is_dir($userDir)) {
				$this->removeDirectory($userDir);
			}
		}
	}

	private function removeDirectory(string $dir): void {
		if (!is_dir($dir)) {
			return;
		}
		$files = array_diff(scandir($dir), ['.', '..']);
		foreach ($files as $file) {
			$path = $dir . '/' . $file;
			is_dir($path) ? $this->removeDirectory($path) : unlink($path);
		}
		rmdir($dir);
	}

	public function testUserIsolationAtDatabaseLevel(): void {
		$userA = self::TEST_USER_A;
		$userB = self::TEST_USER_B;

		Minz_User::setName($userA);
		$feedNameA = 'User A Tech Feed';
		$feedUrlA = 'https://example.com/tech_a.xml';
		$storedFeedIdA = $this->createTestFeed($feedNameA, $feedUrlA);
		$this->assertGreaterThan(0, $storedFeedIdA, 'Should create feed for user A');

		Minz_ModelPdo::clean();
		Minz_User::setName($userB);
		$feedNameB = 'User B News Feed';
		$feedUrlB = 'https://example.com/news_b.xml';
		$storedFeedIdB = $this->createTestFeed($feedNameB, $feedUrlB);
		$this->assertGreaterThan(0, $storedFeedIdB, 'Should create feed for user B');

		Minz_ModelPdo::clean();
		Minz_User::setName($userA);
		$feedDAO_A = FreshRSS_Factory::createFeedDao();
		$feed_A_found = $feedDAO_A->searchById($storedFeedIdA);
		$this->assertNotNull($feed_A_found, 'User A should find their own feed');
		$this->assertSame($feedNameA, $feed_A_found->name(), 'Should find correct feed name for user A');
		$this->assertSame($feedUrlA, $feed_A_found->url(), 'Should find correct feed URL for user A');

		$feed_A_accessing_B = $feedDAO_A->searchById($storedFeedIdB);
		$this->assertNull($feed_A_accessing_B, 'User A should NOT find user B\'s feed (database isolation)');

		Minz_ModelPdo::clean();
		Minz_User::setName($userB);
		$feedDAO_B = FreshRSS_Factory::createFeedDao();
		$feed_B_found = $feedDAO_B->searchById($storedFeedIdB);
		$this->assertNotNull($feed_B_found, 'User B should find their own feed');
		$this->assertSame($feedNameB, $feed_B_found->name(), 'Should find correct feed name for user B');
		$this->assertSame($feedUrlB, $feed_B_found->url(), 'Should find correct feed URL for user B');

		$feed_B_accessing_A = $feedDAO_B->searchById($storedFeedIdA);
		$this->assertNull($feed_B_accessing_A, 'User B should NOT find user A\'s feed (database isolation)');
	}

	public function testEntryIsolationBetweenUsers(): void {
		$userA = self::TEST_USER_A;
		$userB = self::TEST_USER_B;

		Minz_User::setName($userA);
		$feedIdA = $this->createTestFeed('Feed A', 'https://a.example.com/feed.xml');
		$this->assertGreaterThan(0, $feedIdA);
		$entryTitleA = 'User A Article: PHP 8.3 Released';
		$entryIdA = $this->createTestEntry($feedIdA, $entryTitleA, 'Content for user A article');
		$this->assertGreaterThan(0, $entryIdA);

		Minz_ModelPdo::clean();
		Minz_User::setName($userB);
		$feedIdB = $this->createTestFeed('Feed B', 'https://b.example.com/feed.xml');
		$this->assertGreaterThan(0, $feedIdB);
		$entryTitleB = 'User B Article: New JavaScript Features';
		$entryIdB = $this->createTestEntry($feedIdB, $entryTitleB, 'Content for user B article');
		$this->assertGreaterThan(0, $entryIdB);

		Minz_ModelPdo::clean();
		Minz_User::setName($userA);
		$entryDAO_A = FreshRSS_Factory::createEntryDao();
		$entries_A = $entryDAO_A->listByIds([(string)$entryIdA]);
		$this->assertCount(1, $entries_A, 'User A should find their own entry');
		$entry_A = $entries_A[0];
		$this->assertSame($entryTitleA, $entry_A->title(), 'User A should see their own entry title');

		$entries_A_accessing_B = $entryDAO_A->listByIds([(string)$entryIdB]);
		$this->assertCount(0, $entries_A_accessing_B, 'User A should NOT find user B\'s entry (database isolation)');

		$entries_A_mixed = $entryDAO_A->listByIds([(string)$entryIdA, (string)$entryIdB, '999999']);
		$this->assertCount(1, $entries_A_mixed, 'Should only return entries user A owns');
		$this->assertSame($entryTitleA, $entries_A_mixed[0]->title(), 'Should only return user A\'s entry title');

		Minz_ModelPdo::clean();
		Minz_User::setName($userB);
		$entryDAO_B = FreshRSS_Factory::createEntryDao();
		$entries_B = $entryDAO_B->listByIds([(string)$entryIdB]);
		$this->assertCount(1, $entries_B, 'User B should find their own entry');
		$this->assertSame($entryTitleB, $entries_B[0]->title(), 'User B should see their own entry title');

		$entries_B_accessing_A = $entryDAO_B->listByIds([(string)$entryIdA]);
		$this->assertCount(0, $entries_B_accessing_A, 'User B should NOT find user A\'s entry (database isolation)');
	}

	public function testCategoryIsolationBetweenUsers(): void {
		$userA = self::TEST_USER_A;
		$userB = self::TEST_USER_B;

		Minz_User::setName($userA);
		$categoryDAO_A = FreshRSS_Factory::createCategoryDao();
		$catNameA = 'User A Tech Category';
		$catIdA = $categoryDAO_A->addCategory(['name' => $catNameA]);
		$this->assertGreaterThan(0, $catIdA, 'Should create category for user A');

		Minz_ModelPdo::clean();
		Minz_User::setName($userB);
		$categoryDAO_B = FreshRSS_Factory::createCategoryDao();
		$catNameB = 'User B News Category';
		$catIdB = $categoryDAO_B->addCategory(['name' => $catNameB]);
		$this->assertGreaterThan(0, $catIdB, 'Should create category for user B');

		Minz_ModelPdo::clean();
		Minz_User::setName($userA);
		$categoryDAO_A2 = FreshRSS_Factory::createCategoryDao();
		$cat_A_found = $categoryDAO_A2->searchById($catIdA);
		$this->assertNotNull($cat_A_found, 'User A should find their own category');
		$this->assertSame($catNameA, $cat_A_found->name(), 'User A should see their own category name');

		$cat_A_accessing_B = $categoryDAO_A2->searchById($catIdB);
		$this->assertNull($cat_A_accessing_B, 'User A should NOT find user B\'s category (database isolation)');

		$cat_A_by_name = $categoryDAO_A2->searchByName($catNameA);
		$this->assertNotNull($cat_A_by_name, 'User A should find category by name');
		$this->assertSame($catIdA, $cat_A_by_name->id());

		$cat_A_by_name_B = $categoryDAO_A2->searchByName($catNameB);
		$this->assertNull($cat_A_by_name_B, 'User A should NOT find user B\'s category by name');
	}

	public function testNonExistentIdsReturnConsistentResults(): void {
		$userA = self::TEST_USER_A;

		Minz_User::setName($userA);
		$this->createTestFeed('Existing Feed', 'https://example.com/existing.xml');

		$feedDAO = FreshRSS_Factory::createFeedDao();

		$nonExistentFeed1 = $feedDAO->searchById(999999);
		$nonExistentFeed2 = $feedDAO->searchById(-1);
		$nonExistentFeed3 = $feedDAO->searchById(0);

		$this->assertNull($nonExistentFeed1, 'Non-existent ID 999999 should return null');
		$this->assertNull($nonExistentFeed2, 'Non-existent ID -1 should return null');
		$this->assertNull($nonExistentFeed3, 'Non-existent ID 0 should return null');

		$entryDAO = FreshRSS_Factory::createEntryDao();

		$nonExistentEntries1 = $entryDAO->listByIds(['999999']);
		$nonExistentEntries2 = $entryDAO->listByIds(['-1', '0', '123456']);

		$this->assertCount(0, $nonExistentEntries1, 'Non-existent entry IDs should return empty array');
		$this->assertCount(0, $nonExistentEntries2, 'Multiple non-existent entry IDs should return empty array');

		$categoryDAO = FreshRSS_Factory::createCategoryDao();

		$nonExistentCat1 = $categoryDAO->searchById(999999);
		$nonExistentCat2 = $categoryDAO->searchByName('NonExistentCategoryNameXYZ');

		$this->assertNull($nonExistentCat1, 'Non-existent category ID should return null');
		$this->assertNull($nonExistentCat2, 'Non-existent category name should return null');
	}

	public function testCrossUserAccessDoesNotLeakData(): void {
		$userA = self::TEST_USER_A;
		$userB = self::TEST_USER_B;

		Minz_User::setName($userB);
		$feedIdB = $this->createTestFeed('User B Private Feed', 'https://b.example.com/private.xml');
		$entryIdB = $this->createTestEntry($feedIdB, 'User B Private Article', 'Sensitive content only for user B');
		$categoryDAO_B = FreshRSS_Factory::createCategoryDao();
		$catIdB = $categoryDAO_B->addCategory(['name' => 'User B Private Category']);

		Minz_ModelPdo::clean();
		Minz_User::setName($userA);

		$feedDAO_A = FreshRSS_Factory::createFeedDao();
		$feed = $feedDAO_A->searchById($feedIdB);
		$this->assertNull($feed, 'Accessing another user\'s feed ID should return null (not false, not empty object)');

		$entryDAO_A = FreshRSS_Factory::createEntryDao();
		$entries = $entryDAO_A->listByIds([(string)$entryIdB]);
		$this->assertCount(0, $entries, 'Accessing another user\'s entry ID should return empty array');
		foreach ($entries as $entry) {
			$this->assertStringNotContainsString('User B', $entry->title() ?? '', 'Should never see user B\'s data');
			$this->assertStringNotContainsString('Private', $entry->title() ?? '', 'Should never see user B\'s data');
		}

		$categoryDAO_A = FreshRSS_Factory::createCategoryDao();
		$cat = $categoryDAO_A->searchById($catIdB);
		$this->assertNull($cat, 'Accessing another user\'s category ID should return null');

		$catByName = $categoryDAO_A->searchByName('User B Private Category');
		$this->assertNull($catByName, 'Accessing another user\'s category by name should return null');
	}

	public function testNormalUserCanAccessOwnData(): void {
		$userA = self::TEST_USER_A;

		Minz_User::setName($userA);

		$feedName = 'My Personal Tech Feed';
		$feedUrl = 'https://myexample.com/tech.xml';
		$feedId = $this->createTestFeed($feedName, $feedUrl);
		$this->assertGreaterThan(0, $feedId);

		$entryTitle = 'My Article: FreshRSS Tips';
		$entryId = $this->createTestEntry($feedId, $entryTitle, 'My personal article content');
		$this->assertGreaterThan(0, $entryId);

		$categoryDAO = FreshRSS_Factory::createCategoryDao();
		$catName = 'My Tech Category';
		$catId = $categoryDAO->addCategory(['name' => $catName]);
		$this->assertGreaterThan(0, $catId);

		Minz_ModelPdo::clean();
		Minz_User::setName($userA);

		$feedDAO = FreshRSS_Factory::createFeedDao();
		$feed = $feedDAO->searchById($feedId);
		$this->assertNotNull($feed, 'Should find own feed');
		$this->assertSame($feedName, $feed->name(), 'Should see own feed name');
		$this->assertSame($feedUrl, $feed->url(), 'Should see own feed URL');

		$entryDAO = FreshRSS_Factory::createEntryDao();
		$entries = $entryDAO->listByIds([(string)$entryId]);
		$this->assertCount(1, $entries, 'Should find own entry');
		$this->assertSame($entryTitle, $entries[0]->title(), 'Should see own entry title');

		$categoryDAO2 = FreshRSS_Factory::createCategoryDao();
		$cat = $categoryDAO2->searchById($catId);
		$this->assertNotNull($cat, 'Should find own category');
		$this->assertSame($catName, $cat->name(), 'Should see own category name');
	}

	/**
	 * @return list<array{int}>
	 */
	public static function provideInvalidFeedIds(): array {
		return [
			[0],
			[-1],
			[-999],
			[999999],
			[PHP_INT_MAX],
		];
	}

	#[DataProvider('provideInvalidFeedIds')]
	public function testInvalidFeedIdsReturnNullConsistently(int $invalidId): void {
		$userA = self::TEST_USER_A;
		Minz_User::setName($userA);

		$feedDAO = FreshRSS_Factory::createFeedDao();
		$result = $feedDAO->searchById($invalidId);

		$this->assertNull($result, "Feed ID $invalidId should consistently return null");
	}

	private function createTestFeed(string $name, string $url): int {
		$feedDAO = FreshRSS_Factory::createFeedDao();

		$feedData = [
			'url' => $url,
			'kind' => FreshRSS_Feed::KIND_RSS,
			'category' => FreshRSS_CategoryDAO::DEFAULTCATEGORYID,
			'name' => $name,
			'website' => 'https://example.com',
			'description' => 'Test feed',
			'lastUpdate' => time(),
			'priority' => FreshRSS_Feed::PRIORITY_MAIN_STREAM,
			'pathEntries' => '',
			'httpAuth' => '',
			'error' => 0,
			'ttl' => FreshRSS_Feed::TTL_DEFAULT,
			'attributes' => [],
		];

		$feedId = $feedDAO->addFeed($feedData);
		return is_int($feedId) ? $feedId : 0;
	}

	private function createTestEntry(int $feedId, string $title, string $content): int {
		$entryDAO = FreshRSS_Factory::createEntryDao();

		$entry = new FreshRSS_Entry(
			$feedId,
			'guid_' . bin2hex(random_bytes(8)),
			$title,
			$content,
			''
		);
		$entry->_link('https://example.com/article/' . bin2hex(random_bytes(4)));
		$entry->_date(time());

		$entryId = $entryDAO->addEntry($entry);
		return is_int($entryId) ? $entryId : 0;
	}
}
