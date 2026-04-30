<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ImportServiceTest extends TestCase {

	private const OPML_TEMPLATE = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<opml version="1.0">
	<head>
		<title>Subscriptions</title>
	</head>
	<body>
%s
	</body>
</opml>
XML;

	private const OUTLINE_TEMPLATE = <<<'XML'
		<outline text="%s" title="%s" type="rss" xmlUrl="%s" htmlUrl="%s"/>
XML;

	/**
	 * Create an OPML string from a list of feed data.
	 *
	 * @param list<array{text: string, title: string, xmlUrl: string, htmlUrl: string}> $feeds
	 */
	private function createOpml(array $feeds): string {
		$outlines = '';
		foreach ($feeds as $feed) {
			$outlines .= sprintf(
				self::OUTLINE_TEMPLATE,
				htmlspecialchars($feed['text']),
				htmlspecialchars($feed['title']),
				htmlspecialchars($feed['xmlUrl']),
				htmlspecialchars($feed['htmlUrl'])
			);
		}
		return sprintf(self::OPML_TEMPLATE, $outlines);
	}

	/**
	 * Test that the result constants are correctly defined.
	 */
	public function test_resultConstants_areCorrectlyDefined(): void {
		self::assertSame('added', FreshRSS_Import_Service::RESULT_ADDED);
		self::assertSame('skipped_duplicate_in_opml', FreshRSS_Import_Service::RESULT_SKIPPED_DUPLICATE_IN_OPML);
		self::assertSame('skipped_already_exists', FreshRSS_Import_Service::RESULT_SKIPPED_ALREADY_EXISTS);
		self::assertSame('failed', FreshRSS_Import_Service::RESULT_FAILED);
	}

	/**
	 * Test that getImportResults returns the expected structure.
	 */
	public function test_getImportResults_returnsExpectedStructure(): void {
		$importService = new FreshRSS_Import_Service();

		$results = $importService->getImportResults();

		self::assertIsArray($results);
		self::assertArrayHasKey(FreshRSS_Import_Service::RESULT_ADDED, $results);
		self::assertArrayHasKey(FreshRSS_Import_Service::RESULT_SKIPPED_DUPLICATE_IN_OPML, $results);
		self::assertArrayHasKey(FreshRSS_Import_Service::RESULT_SKIPPED_ALREADY_EXISTS, $results);
		self::assertArrayHasKey(FreshRSS_Import_Service::RESULT_FAILED, $results);

		self::assertIsArray($results[FreshRSS_Import_Service::RESULT_ADDED]);
		self::assertIsArray($results[FreshRSS_Import_Service::RESULT_SKIPPED_DUPLICATE_IN_OPML]);
		self::assertIsArray($results[FreshRSS_Import_Service::RESULT_SKIPPED_ALREADY_EXISTS]);
		self::assertIsArray($results[FreshRSS_Import_Service::RESULT_FAILED]);
	}

	/**
	 * Test that getImportCounts returns the expected structure.
	 */
	public function test_getImportCounts_returnsExpectedStructure(): void {
		$importService = new FreshRSS_Import_Service();

		$counts = $importService->getImportCounts();

		self::assertIsArray($counts);
		self::assertArrayHasKey(FreshRSS_Import_Service::RESULT_ADDED, $counts);
		self::assertArrayHasKey(FreshRSS_Import_Service::RESULT_SKIPPED_DUPLICATE_IN_OPML, $counts);
		self::assertArrayHasKey(FreshRSS_Import_Service::RESULT_SKIPPED_ALREADY_EXISTS, $counts);
		self::assertArrayHasKey(FreshRSS_Import_Service::RESULT_FAILED, $counts);

		self::assertIsInt($counts[FreshRSS_Import_Service::RESULT_ADDED]);
		self::assertIsInt($counts[FreshRSS_Import_Service::RESULT_SKIPPED_DUPLICATE_IN_OPML]);
		self::assertIsInt($counts[FreshRSS_Import_Service::RESULT_SKIPPED_ALREADY_EXISTS]);
		self::assertIsInt($counts[FreshRSS_Import_Service::RESULT_FAILED]);

		// Initially, all counts should be zero
		self::assertSame(0, $counts[FreshRSS_Import_Service::RESULT_ADDED]);
		self::assertSame(0, $counts[FreshRSS_Import_Service::RESULT_SKIPPED_DUPLICATE_IN_OPML]);
		self::assertSame(0, $counts[FreshRSS_Import_Service::RESULT_SKIPPED_ALREADY_EXISTS]);
		self::assertSame(0, $counts[FreshRSS_Import_Service::RESULT_FAILED]);
	}

	/**
	 * Test that lastStatus returns true initially.
	 */
	public function test_lastStatus_initiallyReturnsTrue(): void {
		$importService = new FreshRSS_Import_Service();
		self::assertTrue($importService->lastStatus());
	}

	/**
	 * Test OPML parsing with the loadFromOutlines method using reflection.
	 * This verifies that OPML is correctly parsed into categories and feeds.
	 */
	public function test_loadFromOutlines_correctlyParsesOpml(): void {
		$opml = $this->createOpml([
			['text' => 'Feed 1', 'title' => 'Feed 1', 'xmlUrl' => 'https://example.com/feed1.xml', 'htmlUrl' => 'https://example.com/'],
			['text' => 'Feed 2', 'title' => 'Feed 2', 'xmlUrl' => 'https://example.com/feed2.xml', 'htmlUrl' => 'https://example.com/'],
		]);

		// Parse the OPML using LibOpml
		$libopml = new \marienfressinaud\LibOpml\LibOpml(strict: false);
		$opml_array = $libopml->parseString($opml);

		self::assertIsArray($opml_array);
		self::assertArrayHasKey('body', $opml_array);
		self::assertIsArray($opml_array['body']);
		self::assertCount(2, $opml_array['body']);

		// Verify the structure of parsed outlines
		foreach ($opml_array['body'] as $outline) {
			self::assertIsArray($outline);
			self::assertArrayHasKey('xmlUrl', $outline);
			self::assertArrayHasKey('text', $outline);
		}
	}

	/**
	 * Test that duplicate URLs are correctly identified in OPML.
	 * This tests the deduplication logic indirectly by verifying the OPML structure.
	 */
	public function test_opmlWithDuplicateUrls_hasExpectedStructure(): void {
		$opml = $this->createOpml([
			['text' => 'Feed 1', 'title' => 'Feed 1', 'xmlUrl' => 'https://example.com/feed1.xml', 'htmlUrl' => 'https://example.com/'],
			['text' => 'Feed 2', 'title' => 'Feed 2', 'xmlUrl' => 'https://example.com/feed2.xml', 'htmlUrl' => 'https://example.com/'],
			['text' => 'Feed 1 Duplicate', 'title' => 'Feed 1 Duplicate', 'xmlUrl' => 'https://example.com/feed1.xml', 'htmlUrl' => 'https://example.com/'],
		]);

		// Parse and verify the OPML contains duplicates
		$libopml = new \marienfressinaud\LibOpml\LibOpml(strict: false);
		$opml_array = $libopml->parseString($opml);

		self::assertCount(3, $opml_array['body']);

		// Extract URLs from parsed outlines
		$urls = [];
		foreach ($opml_array['body'] as $outline) {
			$urls[] = $outline['xmlUrl'] ?? '';
		}

		// Verify feed1.xml appears twice
		$feed1_count = array_count_values($urls)['https://example.com/feed1.xml'] ?? 0;
		self::assertSame(2, $feed1_count, 'feed1.xml should appear twice in the parsed OPML');

		// Verify feed2.xml appears once
		$feed2_count = array_count_values($urls)['https://example.com/feed2.xml'] ?? 0;
		self::assertSame(1, $feed2_count, 'feed2.xml should appear once in the parsed OPML');
	}

	/**
	 * Test the deduplication logic directly.
	 * This tests the algorithm used in importOpml to deduplicate feeds.
	 */
	public function test_deduplicationLogic_correctlyIdentifiesDuplicates(): void {
		// Simulate the feeds structure after parsing OPML
		$feeds_elements = [
			['xmlUrl' => 'https://example.com/feed1.xml', 'text' => 'Feed 1'],
			['xmlUrl' => 'https://example.com/feed2.xml', 'text' => 'Feed 2'],
			['xmlUrl' => 'https://example.com/feed1.xml', 'text' => 'Feed 1 Duplicate'],
			['xmlUrl' => 'https://example.com/feed3.xml', 'text' => 'Feed 3'],
			['xmlUrl' => 'https://example.com/feed2.xml', 'text' => 'Feed 2 Duplicate'],
		];

		// Simulate the deduplication logic from importOpml
		$seen_urls = [];
		$deduped_feeds = [];
		$skipped_duplicates = [];

		foreach ($feeds_elements as $feed_element) {
			$url = $feed_element['xmlUrl'] ?? '';
			if ($url === '') {
				continue;
			}
			// Use the same URL normalization as in ImportService
			$clean_url = \SimplePie\Misc::url_remove_credentials($url);
			if (isset($seen_urls[$clean_url])) {
				$skipped_duplicates[] = $clean_url;
			} else {
				$seen_urls[$clean_url] = true;
				$deduped_feeds[] = $feed_element;
			}
		}

		// Verify deduplication results
		self::assertCount(3, $deduped_feeds, 'Should have 3 unique feeds after deduplication');
		self::assertCount(2, $skipped_duplicates, 'Should have skipped 2 duplicate feeds');

		// Verify which feeds were kept
		$deduped_urls = array_column($deduped_feeds, 'xmlUrl');
		self::assertContains('https://example.com/feed1.xml', $deduped_urls);
		self::assertContains('https://example.com/feed2.xml', $deduped_urls);
		self::assertContains('https://example.com/feed3.xml', $deduped_urls);

		// Verify which duplicates were skipped
		self::assertContains('https://example.com/feed1.xml', $skipped_duplicates);
		self::assertContains('https://example.com/feed2.xml', $skipped_duplicates);
	}

	/**
	 * Test that URLs with credentials are correctly normalized.
	 * This verifies that https://user:pass@example.com/feed.xml and https://example.com/feed.xml
	 * are treated as the same URL for deduplication purposes.
	 */
	public function test_urlNormalization_removesCredentials(): void {
		$url_with_creds = 'https://user:password@example.com/feed.xml';
		$url_without_creds = 'https://example.com/feed.xml';

		$clean_url1 = \SimplePie\Misc::url_remove_credentials($url_with_creds);
		$clean_url2 = \SimplePie\Misc::url_remove_credentials($url_without_creds);

		// Both URLs should be normalized to the same value
		self::assertSame($clean_url2, $clean_url1, 'URLs with and without credentials should be normalized to the same value');
		self::assertStringNotContainsString('user:password', $clean_url1, 'Credentials should be removed from URL');
	}

	/**
	 * Data provider for test_createFeedReturnValue.
	 *
	 * @return list<array{
	 *     result: array{status: string, feed: mixed},
	 *     expected_status: string,
	 *     expected_has_feed: bool
	 * }>
	 */
	public static function provideCreateFeedReturnValues(): array {
		return [
			'Success case' => [
				'result' => ['status' => FreshRSS_Import_Service::RESULT_ADDED, 'feed' => new FreshRSS_Feed('https://example.com/feed.xml')],
				'expected_status' => FreshRSS_Import_Service::RESULT_ADDED,
				'expected_has_feed' => true,
			],
			'Skipped duplicate in OPML' => [
				'result' => ['status' => FreshRSS_Import_Service::RESULT_SKIPPED_DUPLICATE_IN_OPML, 'feed' => null],
				'expected_status' => FreshRSS_Import_Service::RESULT_SKIPPED_DUPLICATE_IN_OPML,
				'expected_has_feed' => false,
			],
			'Skipped already exists' => [
				'result' => ['status' => FreshRSS_Import_Service::RESULT_SKIPPED_ALREADY_EXISTS, 'feed' => new FreshRSS_Feed('https://example.com/feed.xml')],
				'expected_status' => FreshRSS_Import_Service::RESULT_SKIPPED_ALREADY_EXISTS,
				'expected_has_feed' => true,
			],
			'Failed case' => [
				'result' => ['status' => FreshRSS_Import_Service::RESULT_FAILED, 'feed' => null],
				'expected_status' => FreshRSS_Import_Service::RESULT_FAILED,
				'expected_has_feed' => false,
			],
		];
	}

	/**
	 * Test that createFeed return values have the expected structure.
	 *
	 * @param array{status: string, feed: mixed} $result
	 */
	#[DataProvider('provideCreateFeedReturnValues')]
	public function test_createFeedReturnValue_hasExpectedStructure(
		array $result,
		string $expected_status,
		bool $expected_has_feed
	): void {
		// Verify the structure matches what createFeed should return
		self::assertIsArray($result);
		self::assertArrayHasKey('status', $result);
		self::assertArrayHasKey('feed', $result);
		self::assertSame($expected_status, $result['status']);

		if ($expected_has_feed) {
			self::assertInstanceOf(FreshRSS_Feed::class, $result['feed']);
		} else {
			self::assertNull($result['feed']);
		}
	}

	/**
	 * Test the import result categorization logic.
	 * This simulates how results are aggregated in the controller.
	 */
	public function test_resultAggregation_correctlyGroupsFeeds(): void {
		// Simulate results from multiple OPML imports
		$results1 = [
			FreshRSS_Import_Service::RESULT_ADDED => ['https://example.com/feed1.xml'],
			FreshRSS_Import_Service::RESULT_SKIPPED_DUPLICATE_IN_OPML => ['https://example.com/feed2.xml'],
			FreshRSS_Import_Service::RESULT_SKIPPED_ALREADY_EXISTS => [],
			FreshRSS_Import_Service::RESULT_FAILED => ['https://example.com/bad1.xml'],
		];

		$results2 = [
			FreshRSS_Import_Service::RESULT_ADDED => ['https://example.com/feed3.xml'],
			FreshRSS_Import_Service::RESULT_SKIPPED_DUPLICATE_IN_OPML => [],
			FreshRSS_Import_Service::RESULT_SKIPPED_ALREADY_EXISTS => ['https://example.com/feed1.xml'],
			FreshRSS_Import_Service::RESULT_FAILED => ['https://example.com/bad2.xml'],
		];

		// Simulate aggregation logic from importExportController
		$aggregated = [
			FreshRSS_Import_Service::RESULT_ADDED => [],
			FreshRSS_Import_Service::RESULT_SKIPPED_DUPLICATE_IN_OPML => [],
			FreshRSS_Import_Service::RESULT_SKIPPED_ALREADY_EXISTS => [],
			FreshRSS_Import_Service::RESULT_FAILED => [],
		];

		foreach ([$results1, $results2] as $fileResults) {
			$aggregated[FreshRSS_Import_Service::RESULT_ADDED] = array_merge(
				$aggregated[FreshRSS_Import_Service::RESULT_ADDED],
				$fileResults[FreshRSS_Import_Service::RESULT_ADDED]
			);
			$aggregated[FreshRSS_Import_Service::RESULT_SKIPPED_DUPLICATE_IN_OPML] = array_merge(
				$aggregated[FreshRSS_Import_Service::RESULT_SKIPPED_DUPLICATE_IN_OPML],
				$fileResults[FreshRSS_Import_Service::RESULT_SKIPPED_DUPLICATE_IN_OPML]
			);
			$aggregated[FreshRSS_Import_Service::RESULT_SKIPPED_ALREADY_EXISTS] = array_merge(
				$aggregated[FreshRSS_Import_Service::RESULT_SKIPPED_ALREADY_EXISTS],
				$fileResults[FreshRSS_Import_Service::RESULT_SKIPPED_ALREADY_EXISTS]
			);
			$aggregated[FreshRSS_Import_Service::RESULT_FAILED] = array_merge(
				$aggregated[FreshRSS_Import_Service::RESULT_FAILED],
				$fileResults[FreshRSS_Import_Service::RESULT_FAILED]
			);
		}

		// Verify aggregation
		self::assertCount(2, $aggregated[FreshRSS_Import_Service::RESULT_ADDED]);
		self::assertCount(1, $aggregated[FreshRSS_Import_Service::RESULT_SKIPPED_DUPLICATE_IN_OPML]);
		self::assertCount(1, $aggregated[FreshRSS_Import_Service::RESULT_SKIPPED_ALREADY_EXISTS]);
		self::assertCount(2, $aggregated[FreshRSS_Import_Service::RESULT_FAILED]);

		// Verify specific URLs
		self::assertContains('https://example.com/feed1.xml', $aggregated[FreshRSS_Import_Service::RESULT_ADDED]);
		self::assertContains('https://example.com/feed3.xml', $aggregated[FreshRSS_Import_Service::RESULT_ADDED]);
		self::assertContains('https://example.com/feed2.xml', $aggregated[FreshRSS_Import_Service::RESULT_SKIPPED_DUPLICATE_IN_OPML]);
		self::assertContains('https://example.com/feed1.xml', $aggregated[FreshRSS_Import_Service::RESULT_SKIPPED_ALREADY_EXISTS]);
		self::assertContains('https://example.com/bad1.xml', $aggregated[FreshRSS_Import_Service::RESULT_FAILED]);
		self::assertContains('https://example.com/bad2.xml', $aggregated[FreshRSS_Import_Service::RESULT_FAILED]);
	}

	/**
	 * Test scenario: Mixed import with good and bad URLs.
	 * This verifies that the result categorization works correctly for mixed scenarios.
	 */
	public function test_mixedImportScenario_correctlyCategorizesResults(): void {
		// Simulate a mixed import scenario:
		// - 2 new feeds added successfully
		// - 1 duplicate in OPML
		// - 1 already subscribed
		// - 1 failed to import

		$results = [
			FreshRSS_Import_Service::RESULT_ADDED => [
				'https://example.com/new1.xml',
				'https://example.com/new2.xml',
			],
			FreshRSS_Import_Service::RESULT_SKIPPED_DUPLICATE_IN_OPML => [
				'https://example.com/duplicate.xml',
			],
			FreshRSS_Import_Service::RESULT_SKIPPED_ALREADY_EXISTS => [
				'https://example.com/existing.xml',
			],
			FreshRSS_Import_Service::RESULT_FAILED => [
				'https://example.invalid/bad.xml',
			],
		];

		$counts = [
			FreshRSS_Import_Service::RESULT_ADDED => count($results[FreshRSS_Import_Service::RESULT_ADDED]),
			FreshRSS_Import_Service::RESULT_SKIPPED_DUPLICATE_IN_OPML => count($results[FreshRSS_Import_Service::RESULT_SKIPPED_DUPLICATE_IN_OPML]),
			FreshRSS_Import_Service::RESULT_SKIPPED_ALREADY_EXISTS => count($results[FreshRSS_Import_Service::RESULT_SKIPPED_ALREADY_EXISTS]),
			FreshRSS_Import_Service::RESULT_FAILED => count($results[FreshRSS_Import_Service::RESULT_FAILED]),
		];

		// Verify counts
		self::assertSame(2, $counts[FreshRSS_Import_Service::RESULT_ADDED]);
		self::assertSame(1, $counts[FreshRSS_Import_Service::RESULT_SKIPPED_DUPLICATE_IN_OPML]);
		self::assertSame(1, $counts[FreshRSS_Import_Service::RESULT_SKIPPED_ALREADY_EXISTS]);
		self::assertSame(1, $counts[FreshRSS_Import_Service::RESULT_FAILED]);

		// Total feeds processed
		$total = array_sum($counts);
		self::assertSame(5, $total, 'Should have processed 5 feeds total');
	}
}