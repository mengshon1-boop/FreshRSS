<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GReaderUserIsolationTest extends TestCase {

	private const TEST_USER_A = 'test_user_a_isolation';
	private const TEST_USER_B = 'test_user_b_isolation';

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

	public function testCrossUserFeedAccessReturnsNullLikeNonExistent(): void {
		$userA = self::TEST_USER_A;
		$userB = self::TEST_USER_B;

		Minz_User::setName($userB);
		$feedIdB = $this->createTestFeed('User B Secret Feed', 'https://b.example.com/secret.xml');
		$this->assertGreaterThan(0, $feedIdB);

		Minz_ModelPdo::clean();
		Minz_User::setName($userA);
		$feedIdA = $this->createTestFeed('User A Public Feed', 'https://a.example.com/public.xml');
		$this->assertGreaterThan(0, $feedIdA);

		$feedDAO = FreshRSS_Factory::createFeedDao();

		$ownFeed = $feedDAO->searchById($feedIdA);
		$this->assertNotNull($ownFeed, 'User A should find their own feed');
		$this->assertSame('User A Public Feed', $ownFeed->name(), 'User A should see their own feed name');
		$this->assertSame('https://a.example.com/public.xml', $ownFeed->url(), 'User A should see their own feed URL');

		$crossUserFeed = $feedDAO->searchById($feedIdB);
		$this->assertNull($crossUserFeed, 'User A accessing user B\'s feed ID should return null');

		$nonExistentFeed1 = $feedDAO->searchById(999999);
		$nonExistentFeed2 = $feedDAO->searchById(-1);
		$nonExistentFeed3 = $feedDAO->searchById(0);

		$this->assertNull($nonExistentFeed1, 'Non-existent feed ID should return null');
		$this->assertNull($nonExistentFeed2, 'Non-existent feed ID should return null');
		$this->assertNull($nonExistentFeed3, 'Non-existent feed ID should return null');

		$this->assertSame(
			$crossUserFeed,
			$nonExistentFeed1,
			'Cross-user feed access should return same result as non-existent feed (null)'
		);
	}

	public function testCrossUserEntryAccessReturnsEmptyLikeNonExistent(): void {
		$userA = self::TEST_USER_A;
		$userB = self::TEST_USER_B;

		Minz_User::setName($userB);
		$feedIdB = $this->createTestFeed('Feed B', 'https://b.example.com/feed.xml');
		$entryTitleB = 'User B Confidential: Q4 Financial Results';
		$entryIdB = $this->createTestEntry($feedIdB, $entryTitleB, 'Sensitive financial data...');
		$this->assertGreaterThan(0, $entryIdB);

		Minz_ModelPdo::clean();
		Minz_User::setName($userA);
		$feedIdA = $this->createTestFeed('Feed A', 'https://a.example.com/feed.xml');
		$entryTitleA = 'User A Public: Tech News';
		$entryIdA = $this->createTestEntry($feedIdA, $entryTitleA, 'Public tech news content...');
		$this->assertGreaterThan(0, $entryIdA);

		$entryDAO = FreshRSS_Factory::createEntryDao();

		$ownEntries = $entryDAO->listByIds([(string)$entryIdA]);
		$this->assertCount(1, $ownEntries, 'User A should find their own entry');
		$this->assertSame($entryTitleA, $ownEntries[0]->title(), 'User A should see their own entry title');

		$crossUserEntries = $entryDAO->listByIds([(string)$entryIdB]);
		$this->assertCount(0, $crossUserEntries, 'User A accessing user B\'s entry ID should return empty array');

		$nonExistentEntries1 = $entryDAO->listByIds(['999999']);
		$nonExistentEntries2 = $entryDAO->listByIds(['-1', '0', '123456']);

		$this->assertCount(0, $nonExistentEntries1, 'Non-existent entry IDs should return empty array');
		$this->assertCount(0, $nonExistentEntries2, 'Non-existent entry IDs should return empty array');

		$this->assertEquals(
			$crossUserEntries,
			$nonExistentEntries1,
			'Cross-user entry access should return same result as non-existent entry (empty array)'
		);

		$mixedEntries = $entryDAO->listByIds([(string)$entryIdA, (string)$entryIdB, '999999']);
		$this->assertCount(1, $mixedEntries, 'Should only return entries user A owns');
		$this->assertSame($entryTitleA, $mixedEntries[0]->title(), 'Should only return user A\'s entry title');

		foreach ($mixedEntries as $entry) {
			$this->assertStringNotContainsString('User B', $entry->title() ?? '', 'Should never see user B\'s data');
			$this->assertStringNotContainsString('Confidential', $entry->title() ?? '', 'Should never see user B\'s sensitive data');
			$this->assertStringNotContainsString('Q4 Financial', $entry->title() ?? '', 'Should never see user B\'s sensitive data');
		}
	}

	public function testCrossUserCategoryAccessReturnsNullLikeNonExistent(): void {
		$userA = self::TEST_USER_A;
		$userB = self::TEST_USER_B;

		Minz_User::setName($userB);
		$categoryDAO_B = FreshRSS_Factory::createCategoryDao();
		$catNameB = 'User B Private Projects';
		$catIdB = $categoryDAO_B->addCategory(['name' => $catNameB]);
		$this->assertGreaterThan(0, $catIdB);

		Minz_ModelPdo::clean();
		Minz_User::setName($userA);
		$categoryDAO_A = FreshRSS_Factory::createCategoryDao();
		$catNameA = 'User A Public Categories';
		$catIdA = $categoryDAO_A->addCategory(['name' => $catNameA]);
		$this->assertGreaterThan(0, $catIdA);

		$ownCatById = $categoryDAO_A->searchById($catIdA);
		$this->assertNotNull($ownCatById, 'User A should find their own category by ID');
		$this->assertSame($catNameA, $ownCatById->name(), 'User A should see their own category name');

		$ownCatByName = $categoryDAO_A->searchByName($catNameA);
		$this->assertNotNull($ownCatByName, 'User A should find their own category by name');
		$this->assertSame($catIdA, $ownCatByName->id(), 'User A should get correct category ID');

		$crossUserCatById = $categoryDAO_A->searchById($catIdB);
		$this->assertNull($crossUserCatById, 'User A accessing user B\'s category ID should return null');

		$crossUserCatByName = $categoryDAO_A->searchByName($catNameB);
		$this->assertNull($crossUserCatByName, 'User A accessing user B\'s category by name should return null');

		$nonExistentCat1 = $categoryDAO_A->searchById(999999);
		$nonExistentCat2 = $categoryDAO_A->searchByName('NonExistentCategoryNameXYZ123');

		$this->assertNull($nonExistentCat1, 'Non-existent category ID should return null');
		$this->assertNull($nonExistentCat2, 'Non-existent category name should return null');

		$this->assertSame(
			$crossUserCatById,
			$nonExistentCat1,
			'Cross-user category access should return same result as non-existent category (null)'
		);
	}

	public function testFeedIdValidationConsistency(): void {
		$userA = self::TEST_USER_A;
		$userB = self::TEST_USER_B;

		Minz_User::setName($userB);
		$feedIdB = $this->createTestFeed('User B Feed', 'https://b.example.com/feed.xml');
		$this->assertGreaterThan(0, $feedIdB);

		Minz_ModelPdo::clean();
		Minz_User::setName($userA);
		$feedIdA = $this->createTestFeed('User A Feed', 'https://a.example.com/feed.xml');
		$this->assertGreaterThan(0, $feedIdA);

		$feedDAO = FreshRSS_Factory::createFeedDao();

		$validFeed = $feedDAO->searchById($feedIdA);
		$this->assertNotNull($validFeed);

		$crossUserFeed = $feedDAO->searchById($feedIdB);
		$nonExistentFeed = $feedDAO->searchById(999999);

		$this->assertNull($crossUserFeed, 'Cross-user feed ID should return null');
		$this->assertNull($nonExistentFeed, 'Non-existent feed ID should return null');

		$this->assertSame(
			$crossUserFeed,
			$nonExistentFeed,
			'Cross-user and non-existent feed IDs should both return null - no information leakage'
		);
	}

	public function testEntryIdValidationConsistency(): void {
		$userA = self::TEST_USER_A;
		$userB = self::TEST_USER_B;

		Minz_User::setName($userB);
		$feedIdB = $this->createTestFeed('Feed B', 'https://b.example.com/feed.xml');
		$entryIdB = $this->createTestEntry($feedIdB, 'User B Entry', 'Content B');
		$this->assertGreaterThan(0, $entryIdB);

		Minz_ModelPdo::clean();
		Minz_User::setName($userA);
		$feedIdA = $this->createTestFeed('Feed A', 'https://a.example.com/feed.xml');
		$entryIdA = $this->createTestEntry($feedIdA, 'User A Entry', 'Content A');
		$this->assertGreaterThan(0, $entryIdA);

		$entryDAO = FreshRSS_Factory::createEntryDao();

		$validEntries = $entryDAO->listByIds([(string)$entryIdA]);
		$this->assertCount(1, $validEntries);

		$crossUserEntries = $entryDAO->listByIds([(string)$entryIdB]);
		$nonExistentEntries = $entryDAO->listByIds(['999999']);

		$this->assertCount(0, $crossUserEntries, 'Cross-user entry IDs should return empty array');
		$this->assertCount(0, $nonExistentEntries, 'Non-existent entry IDs should return empty array');

		$this->assertEquals(
			$crossUserEntries,
			$nonExistentEntries,
			'Cross-user and non-existent entry IDs should both return empty array - no information leakage'
		);
	}

	public function testNormalUserCanAccessOwnDataSuccessfully(): void {
		$userA = self::TEST_USER_A;

		Minz_User::setName($userA);

		$feedName = 'My Personal Tech Feed';
		$feedUrl = 'https://myexample.com/tech.xml';
		$feedId = $this->createTestFeed($feedName, $feedUrl);
		$this->assertGreaterThan(0, $feedId);

		$entryTitle = 'My Article: FreshRSS Tips and Tricks';
		$entryId = $this->createTestEntry($feedId, $entryTitle, 'FreshRSS is a great RSS aggregator...');
		$this->assertGreaterThan(0, $entryId);

		$categoryDAO = FreshRSS_Factory::createCategoryDao();
		$catName = 'My Tech Articles';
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

		$catByName = $categoryDAO2->searchByName($catName);
		$this->assertNotNull($catByName, 'Should find own category by name');
		$this->assertSame($catId, $catByName->id(), 'Should get correct category ID');
	}

	/**
	 * @return list<array{int}>
	 */
	public static function provideInvalidIds(): array {
		return [
			[0],
			[-1],
			[-999],
			[999999],
			[PHP_INT_MAX],
		];
	}

	#[DataProvider('provideInvalidIds')]
	public function testInvalidIdsReturnConsistentResults(int $invalidId): void {
		$userA = self::TEST_USER_A;
		Minz_User::setName($userA);

		$feedDAO = FreshRSS_Factory::createFeedDao();
		$feedResult = $feedDAO->searchById($invalidId);
		$this->assertNull($feedResult, "Invalid feed ID $invalidId should return null");

		$categoryDAO = FreshRSS_Factory::createCategoryDao();
		$catResult = $categoryDAO->searchById($invalidId);
		$this->assertNull($catResult, "Invalid category ID $invalidId should return null");

		$entryDAO = FreshRSS_Factory::createEntryDao();
		$entryResult = $entryDAO->listByIds([(string)$invalidId]);
		$this->assertCount(0, $entryResult, "Invalid entry ID $invalidId should return empty array");
	}

	public function testCrossUserAccessDoesNotLeakAnyData(): void {
		$userA = self::TEST_USER_A;
		$userB = self::TEST_USER_B;

		Minz_User::setName($userB);
		$feedIdB = $this->createTestFeed(
			'User B Super Secret Feed: Project X',
			'https://secret-b.example.com/project-x.xml'
		);
		$entryIdB = $this->createTestEntry(
			$feedIdB,
			'User B Confidential: Project X Launch Date Q1 2025',
			'Highly sensitive content about Project X...'
		);
		$categoryDAO_B = FreshRSS_Factory::createCategoryDao();
		$catIdB = $categoryDAO_B->addCategory(['name' => 'User B Top Secret Projects']);

		Minz_ModelPdo::clean();
		Minz_User::setName($userA);

		$feedDAO_A = FreshRSS_Factory::createFeedDao();
		$feed = $feedDAO_A->searchById($feedIdB);
		$this->assertNull(
			$feed,
			'Accessing another user\'s feed ID should return null - no feed name leakage'
		);

		$entryDAO_A = FreshRSS_Factory::createEntryDao();
		$entries = $entryDAO_A->listByIds([(string)$entryIdB]);
		$this->assertCount(
			0,
			$entries,
			'Accessing another user\'s entry ID should return empty array - no entry title leakage'
		);
		foreach ($entries as $entry) {
			$this->fail('Should never reach here - no entries should be returned');
		}

		$categoryDAO_A = FreshRSS_Factory::createCategoryDao();
		$cat = $categoryDAO_A->searchById($catIdB);
		$this->assertNull(
			$cat,
			'Accessing another user\'s category ID should return null - no category name leakage'
		);

		$catByName = $categoryDAO_A->searchByName('User B Top Secret Projects');
		$this->assertNull(
			$catByName,
			'Accessing another user\'s category by name should return null - no category name leakage'
		);

		$feedByUrl = $feedDAO_A->searchByUrl('https://secret-b.example.com/project-x.xml');
		$this->assertNull(
			$feedByUrl,
			'Accessing another user\'s feed by URL should return null - no feed data leakage'
		);
	}

	private function createTestFeed(string $name, string $url): int {
		$feedDAO = FreshRSS_Factory::createFeedDao();

		$feedData = [
			'url' => $url,
			'kind' => FreshRSS_Feed::KIND_RSS,
			'category' => FreshRSS_CategoryDAO::DEFAULTCATEGORYID,
			'name' => $name,
			'website' => 'https://example.com',
			'description' => 'Test feed for isolation testing',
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
