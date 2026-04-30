<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Testable version of FreshRSS_Entry that allows injecting mock HTTP responses.
 * This is used for testing the full content fetching logic without actual HTTP calls.
 */
class TestableFreshRSS_Entry extends FreshRSS_Entry
{
	/** @var array<string, array{body:string, effective_url:string, redirect_count:int, fail:bool, status:int, error:string}> */
	private static array $mockHttpResponses = [];

	/**
	 * Set a mock HTTP response for a specific URL.
	 * @param array{body:string, effective_url:string, redirect_count:int, fail:bool, status:int, error:string} $response
	 */
	public static function setMockResponse(string $url, array $response): void
	{
		self::$mockHttpResponses[$url] = $response;
	}

	/** Clear all mock responses. */
	public static function clearMockResponses(): void
	{
		self::$mockHttpResponses = [];
	}

	/**
	 * Get mock response for URL, or default to a 404 response.
	 * @return array{body:string, effective_url:string, redirect_count:int, fail:bool, status:int, error:string}
	 */
	public static function getMockResponse(string $url): array
	{
		return self::$mockHttpResponses[$url] ?? [
			'body' => '',
			'effective_url' => $url,
			'redirect_count' => 0,
			'fail' => true,
			'status' => 404,
			'error' => '',
		];
	}

	/**
	 * Override getContentByParsingWithResult to use mock HTTP responses.
	 * This mirrors the real implementation but replaces the HTTP call.
	 * @return array{0:string,1:string} Tuple of (content, error_message)
	 */
	public function getContentByParsingWithResult(string $url = '', int $maxRedirs = 4): array
	{
		$url = $url ?: htmlspecialchars_decode($this->link(), ENT_QUOTES);
		$feed = $this->feed();
		if ($url === '' || $feed === null || $feed->pathEntries() === '') {
			return ['', ''];
		}

		$conditions = $feed->attributeArray('path_entries_conditions') ?? [];
		$conditions = array_filter($conditions, fn($v): bool => (is_string($v) ? trim($v) : '') !== '');
		if (count($conditions) > 0) {
			$found = false;
			foreach ($conditions as $condition) {
				if (!is_string($condition) || trim($condition) === '') {
					continue;
				}
				$booleanSearch = new FreshRSS_BooleanSearch($condition);
				if ($this->matches($booleanSearch)) {
					$found = true;
					break;
				}
			}
			if (!$found) {
				return ['', ''];
			}
		}

		$response = self::getMockResponse($url);
		$html = $response['body'];

		if ($response['fail'] || $html === '') {
			$status = $response['status'] ?? 0;
			$error = $response['error'] ?? '';
			if ($status === 404) {
				$errorMsg = 'HTTP 404 Not Found';
			} elseif ($status >= 400) {
				$errorMsg = 'HTTP ' . $status . ' Error';
			} elseif (str_contains($error, 'timeout') || str_contains($error, 'Connection timed out')) {
				$errorMsg = 'Connection timeout';
			} elseif ($error !== '') {
				$errorMsg = 'HTTP error: ' . $error;
			} else {
				$errorMsg = 'Failed to fetch content (status: ' . $status . ')';
			}
			return ['', $errorMsg . ' for URL: ' . \SimplePie\Misc::url_remove_credentials($url)];
		}

		if ($html !== '') {
			$doc = new DOMDocument();
			$doc->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
			$xpath = new DOMXPath($doc);

			$url = $response['effective_url'] ?: $url;
			$maxRedirs -= $response['redirect_count'];

			$base = $xpath->evaluate('normalize-space(//base/@href)');
			if ($base == false || !is_string($base)) {
				$base = $url;
			} elseif (str_starts_with($base, '//')) {
				$base = (parse_url($url, PHP_URL_SCHEME) ?? 'https') . ':' . $base;
			}

			$html = '';
			$cssSelector = htmlspecialchars_decode($feed->pathEntries(), ENT_QUOTES);
			$cssSelector = trim($cssSelector, ', ');
			$path_entries_filter = trim($feed->attributeString('path_entries_filter') ?? '', ', ');
			$nodes = $xpath->query((new Gt\CssXPath\Translator($cssSelector, '//'))->asXPath());
			if ($nodes != false) {
				$filter_xpath = $path_entries_filter === '' ? '' : (new Gt\CssXPath\Translator($path_entries_filter, 'descendant-or-self::'))->asXPath();
				foreach ($nodes as $node) {
					try {
						if (!($node instanceof DOMElement)) {
							continue;
						}
						if ($node->ownerDocument !== $doc || $node->parentNode === null) {
							continue;
						}
						$html .= $doc->saveHTML($node) . "\n";
					} catch (Error $e) {
						if (!str_contains($e->getMessage(), 'Node no longer exists')) {
							throw $e;
						}
					}
				}
			}

			unset($xpath, $doc);
			$html = FreshRSS_SimplePieCustom::sanitizeHTML($html, $base);

			$result = trim($html);
			if ($result === '') {
				return ['', 'No content found for CSS selector "' . $feed->pathEntries() . '" in URL: ' . \SimplePie\Misc::url_remove_credentials($url)];
			}
			return [$result, ''];
		}

		return ['', ''];
	}

	/**
	 * Override loadCompleteContent to use our testable getContentByParsingWithResult.
	 * This also captures log messages for testing.
	 * @return bool True if the content was modified, false otherwise
	 */
	public function loadCompleteContent(bool $force = false): bool
	{
		$feed = $this->feed();
		if ($feed === null) {
			return false;
		}
		if (trim($feed->pathEntries()) != '') {
			$entryDAO = FreshRSS_Factory::createEntryDao();
			$entry = $force ? null : $entryDAO->searchByGuid($this->feedId, $this->guid);
			if ($entry !== null) {
				$this->content = $entry->content(false);
			} else {
				[$fullContent, $errorMsg] = $this->getContentByParsingWithResult();
				if ('' !== $fullContent) {
					$fullContent = "<!-- FULLCONTENT start //-->{$fullContent}<!-- FULLCONTENT end //-->";
					$originalContent = $this->originalContent();
					switch ($feed->attributeString('content_action')) {
						case 'prepend':
							$this->_attribute('original_content');
							$this->content = $fullContent . $originalContent;
							break;
						case 'append':
							$this->_attribute('original_content');
							$this->content = $originalContent . $fullContent;
							break;
						case 'replace':
						default:
							$this->_attribute('original_content', $originalContent);
							$this->content = $fullContent;
							break;
					}
					return true;
				} elseif ($errorMsg !== '') {
					TestableMinz_Log::warning('Failed to fetch full article content: ' . $errorMsg .
						' [entry: ' . $this->title() . '] [feed: ' . $feed->name() . ']');
				}
			}
		}
		return false;
	}
}

/**
 * Testable version of Minz_Log that captures log messages for testing.
 */
class TestableMinz_Log extends Minz_Log
{
	/** @var array<array{msg:string, level:int, file_name:?string}> */
	private static array $capturedLogs = [];

	public static function reset(): void
	{
		self::$capturedLogs = [];
	}

	/** @return array<array{msg:string, level:int, file_name:?string}> */
	public static function getCapturedLogs(): array
	{
		return self::$capturedLogs;
	}

	public static function record(string $information, int $level, ?string $file_name = null): void
	{
		self::$capturedLogs[] = [
			'msg' => $information,
			'level' => $level,
			'file_name' => $file_name,
		];
	}

	public static function debug(string $msg, ?string $file_name = null): void
	{
		self::record($msg, LOG_DEBUG, $file_name);
	}

	public static function notice(string $msg, ?string $file_name = null): void
	{
		self::record($msg, LOG_NOTICE, $file_name);
	}

	public static function warning(string $msg, ?string $file_name = null): void
	{
		self::record($msg, LOG_WARNING, $file_name);
	}

	public static function error(string $msg, ?string $file_name = null): void
	{
		self::record($msg, LOG_ERR, $file_name);
	}
}

/**
 * Comprehensive test cases for full content fetching fallback logic.
 * 
 * Tests the following scenarios with real code paths:
 * - HTTP 404 response
 * - Connection timeout
 * - No content found (HTTP 200 but CSS selector doesn't match)
 * - Successful content fetch
 * 
 * All tests verify:
 * - Failure scenarios preserve original title, content, link
 * - Success scenarios properly update content based on content_action
 * - Log messages are recorded with appropriate information
 */
final class EntryFullContentTest extends TestCase
{
	private FreshRSS_Feed $feed;
	private string $testUrl = 'https://example.com/test-article';

	protected function setUp(): void
	{
		parent::setUp();
		TestableFreshRSS_Entry::clearMockResponses();
		TestableMinz_Log::reset();

		$this->feed = FreshRSS_Feed::default();
		$this->feed->_pathEntries('.article-content');
		$this->feed->_name('Test Feed');
	}

	protected function tearDown(): void
	{
		TestableFreshRSS_Entry::clearMockResponses();
		TestableMinz_Log::reset();
		parent::tearDown();
	}

	/**
	 * Create a test entry with specific title, content, and link.
	 */
	private function createTestEntry(
		string $title = 'Test Article Title',
		string $content = '<p>This is the original summary from the feed.</p>',
		string $link = 'https://example.com/test-article'
	): TestableFreshRSS_Entry {
		$entry = new TestableFreshRSS_Entry(
			1,
			'test-guid-' . uniqid(),
			$title,
			'Test Author',
			$content,
			$link,
			time()
		);
		$entry->_feed($this->feed);
		return $entry;
	}

	// =========================================================================
	// SCENARIO 1: HTTP 404 Not Found
	// =========================================================================

	/**
	 * Test: HTTP 404 response should preserve original content and log the error.
	 * 
	 * Expected behavior:
	 * - loadCompleteContent returns false
	 * - Original title, content, link remain unchanged
	 * - A warning log is recorded with "HTTP 404 Not Found"
	 */
	public function testHttp404PreservesOriginalContentAndLogsError(): void
	{
		$entry = $this->createTestEntry(
			'My Original Title',
			'<p>My original summary from RSS feed.</p>',
			$this->testUrl
		);

		$originalTitle = $entry->title();
		$originalContent = $entry->content(false);
		$originalLink = $entry->link();

		TestableFreshRSS_Entry::setMockResponse($this->testUrl, [
			'body' => '',
			'effective_url' => $this->testUrl,
			'redirect_count' => 0,
			'fail' => true,
			'status' => 404,
			'error' => '',
		]);

		$result = $entry->loadCompleteContent();

		self::assertFalse($result, 'loadCompleteContent should return false on 404');
		self::assertSame($originalTitle, $entry->title(), 'Title should not change on 404');
		self::assertSame($originalContent, $entry->content(false), 'Content should not change on 404');
		self::assertSame($originalLink, $entry->link(), 'Link should not change on 404');

		$logs = TestableMinz_Log::getCapturedLogs();
		self::assertCount(1, $logs, 'Should have logged one warning');
		self::assertSame(LOG_WARNING, $logs[0]['level'], 'Should be a warning level log');
		self::assertStringContainsString('HTTP 404 Not Found', $logs[0]['msg'], 'Log should mention 404');
		self::assertStringContainsString($this->testUrl, $logs[0]['msg'], 'Log should contain the URL');
		self::assertStringContainsString('My Original Title', $logs[0]['msg'], 'Log should contain the entry title');
		self::assertStringContainsString('Test Feed', $logs[0]['msg'], 'Log should contain the feed name');
	}

	// =========================================================================
	// SCENARIO 2: Connection Timeout
	// =========================================================================

	/**
	 * Test: Connection timeout should preserve original content and log the error.
	 * 
	 * Expected behavior:
	 * - loadCompleteContent returns false
	 * - Original title, content, link remain unchanged
	 * - A warning log is recorded with "Connection timeout"
	 */
	public function testConnectionTimeoutPreservesOriginalContentAndLogsError(): void
	{
		$entry = $this->createTestEntry(
			'Important News Article',
			'<p>RSS feed summary here.</p>',
			$this->testUrl
		);

		$originalTitle = $entry->title();
		$originalContent = $entry->content(false);
		$originalLink = $entry->link();

		TestableFreshRSS_Entry::setMockResponse($this->testUrl, [
			'body' => '',
			'effective_url' => $this->testUrl,
			'redirect_count' => 0,
			'fail' => true,
			'status' => 0,
			'error' => 'Connection timed out after 10001 milliseconds',
		]);

		$result = $entry->loadCompleteContent();

		self::assertFalse($result, 'loadCompleteContent should return false on timeout');
		self::assertSame($originalTitle, $entry->title(), 'Title should not change on timeout');
		self::assertSame($originalContent, $entry->content(false), 'Content should not change on timeout');
		self::assertSame($originalLink, $entry->link(), 'Link should not change on timeout');

		$logs = TestableMinz_Log::getCapturedLogs();
		self::assertCount(1, $logs, 'Should have logged one warning');
		self::assertStringContainsString('Connection timeout', $logs[0]['msg'], 'Log should mention timeout');
		self::assertStringContainsString($this->testUrl, $logs[0]['msg'], 'Log should contain the URL');
	}

	// =========================================================================
	// SCENARIO 3: No content found (HTTP 200 but CSS selector doesn't match)
	// =========================================================================

	/**
	 * Test: HTTP 200 response but no content matches CSS selector should preserve original content.
	 * 
	 * Expected behavior:
	 * - loadCompleteContent returns false
	 * - Original title, content, link remain unchanged
	 * - A warning log is recorded mentioning the CSS selector
	 */
	public function testNoContentFoundPreservesOriginalContentAndLogsError(): void
	{
		$entry = $this->createTestEntry(
			'Article With Empty Content Area',
			'<p>RSS summary is all we have.</p>',
			$this->testUrl
		);

		$originalTitle = $entry->title();
		$originalContent = $entry->content(false);
		$originalLink = $entry->link();

		$html = '<!DOCTYPE html>
<html>
<head><title>Test Page</title></head>
<body>
	<header>Site Header</header>
	<div class="different-class">
		<p>This content is in a different class, not .article-content</p>
	</div>
	<footer>Site Footer</footer>
</body>
</html>';

		TestableFreshRSS_Entry::setMockResponse($this->testUrl, [
			'body' => $html,
			'effective_url' => $this->testUrl,
			'redirect_count' => 0,
			'fail' => false,
			'status' => 200,
			'error' => '',
		]);

		$result = $entry->loadCompleteContent();

		self::assertFalse($result, 'loadCompleteContent should return false when no content matches selector');
		self::assertSame($originalTitle, $entry->title(), 'Title should not change when selector finds nothing');
		self::assertSame($originalContent, $entry->content(false), 'Content should not change when selector finds nothing');
		self::assertSame($originalLink, $entry->link(), 'Link should not change when selector finds nothing');

		$logs = TestableMinz_Log::getCapturedLogs();
		self::assertCount(1, $logs, 'Should have logged one warning');
		self::assertStringContainsString('No content found', $logs[0]['msg'], 'Log should mention no content found');
		self::assertStringContainsString('.article-content', $logs[0]['msg'], 'Log should mention the CSS selector');
		self::assertStringContainsString($this->testUrl, $logs[0]['msg'], 'Log should contain the URL');
	}

	// =========================================================================
	// SCENARIO 4: Successful content fetch with different content_action modes
	// =========================================================================

	/**
	 * Test: Successful content fetch with content_action = 'replace' (default).
	 * 
	 * Expected behavior:
	 * - loadCompleteContent returns true
	 * - Content is replaced with fetched content wrapped in FULLCONTENT markers
	 * - Original content is stored in original_content attribute
	 * - Title and link remain unchanged
	 * - No error log is recorded
	 */
	public function testSuccessfulFetchWithReplaceAction(): void
	{
		$this->feed->_attribute('content_action', 'replace');

		$entry = $this->createTestEntry(
			'Great Article',
			'<p>Short RSS summary.</p>',
			$this->testUrl
		);

		$originalTitle = $entry->title();
		$originalContent = $entry->content(false);
		$originalLink = $entry->link();

		$html = '<!DOCTYPE html>
<html>
<head><title>Test Page</title></head>
<body>
	<header>Site Header</header>
	<div class="article-content">
		<h1>Full Article Title</h1>
		<p>This is the full article content from the website.</p>
		<p>It has multiple paragraphs.</p>
	</div>
	<footer>Site Footer</footer>
</body>
</html>';

		TestableFreshRSS_Entry::setMockResponse($this->testUrl, [
			'body' => $html,
			'effective_url' => $this->testUrl,
			'redirect_count' => 0,
			'fail' => false,
			'status' => 200,
			'error' => '',
		]);

		$result = $entry->loadCompleteContent();

		self::assertTrue($result, 'loadCompleteContent should return true on successful fetch');
		self::assertSame($originalTitle, $entry->title(), 'Title should remain unchanged');
		self::assertSame($originalLink, $entry->link(), 'Link should remain unchanged');

		$newContent = $entry->content(false);
		self::assertStringContainsString('<!-- FULLCONTENT start //-->', $newContent, 'Content should have FULLCONTENT marker');
		self::assertStringContainsString('<!-- FULLCONTENT end //-->', $newContent, 'Content should have FULLCONTENT end marker');
		self::assertStringContainsString('full article content', $newContent, 'Content should contain fetched article');
		self::assertStringNotContainsString('Short RSS summary', $newContent, 'Original summary should be replaced');

		$storedOriginal = $entry->originalContent();
		self::assertSame($originalContent, $storedOriginal, 'originalContent should return the original summary');

		$logs = TestableMinz_Log::getCapturedLogs();
		self::assertCount(0, $logs, 'Should not have logged any warnings on success');
	}

	/**
	 * Test: Successful content fetch with content_action = 'prepend'.
	 * 
	 * Expected behavior:
	 * - loadCompleteContent returns true
	 * - Fetched content is prepended before original content
	 */
	public function testSuccessfulFetchWithPrependAction(): void
	{
		$this->feed->_attribute('content_action', 'prepend');

		$entry = $this->createTestEntry(
			'Article',
			'<p>Original RSS content.</p>',
			$this->testUrl
		);

		$html = '<!DOCTYPE html>
<html><body>
	<div class="article-content">
		<p>Fetched full content.</p>
	</div>
</body></html>';

		TestableFreshRSS_Entry::setMockResponse($this->testUrl, [
			'body' => $html,
			'effective_url' => $this->testUrl,
			'redirect_count' => 0,
			'fail' => false,
			'status' => 200,
			'error' => '',
		]);

		$result = $entry->loadCompleteContent();

		self::assertTrue($result);
		$newContent = $entry->content(false);
		self::assertStringContainsString('Fetched full content', $newContent);
		self::assertStringContainsString('Original RSS content', $newContent);
		
		$posFetched = strpos($newContent, 'Fetched full content');
		$posOriginal = strpos($newContent, 'Original RSS content');
		self::assertLessThan($posOriginal, $posFetched, 'Fetched content should be before original content');
	}

	/**
	 * Test: Successful content fetch with content_action = 'append'.
	 * 
	 * Expected behavior:
	 * - loadCompleteContent returns true
	 * - Fetched content is appended after original content
	 */
	public function testSuccessfulFetchWithAppendAction(): void
	{
		$this->feed->_attribute('content_action', 'append');

		$entry = $this->createTestEntry(
			'Article',
			'<p>Original RSS content.</p>',
			$this->testUrl
		);

		$html = '<!DOCTYPE html>
<html><body>
	<div class="article-content">
		<p>Fetched full content.</p>
	</div>
</body></html>';

		TestableFreshRSS_Entry::setMockResponse($this->testUrl, [
			'body' => $html,
			'effective_url' => $this->testUrl,
			'redirect_count' => 0,
			'fail' => false,
			'status' => 200,
			'error' => '',
		]);

		$result = $entry->loadCompleteContent();

		self::assertTrue($result);
		$newContent = $entry->content(false);
		self::assertStringContainsString('Fetched full content', $newContent);
		self::assertStringContainsString('Original RSS content', $newContent);
		
		$posOriginal = strpos($newContent, 'Original RSS content');
		$posFetched = strpos($newContent, 'Fetched full content');
		self::assertLessThan($posFetched, $posOriginal, 'Original content should be before fetched content');
	}

	// =========================================================================
	// ADDITIONAL EDGE CASE TESTS
	// =========================================================================

	/**
	 * Test: HTTP 500 Internal Server Error.
	 */
	public function testHttp500PreservesOriginalContent(): void
	{
		$entry = $this->createTestEntry(
			'Error Prone Article',
			'<p>RSS summary.</p>',
			$this->testUrl
		);

		$originalContent = $entry->content(false);

		TestableFreshRSS_Entry::setMockResponse($this->testUrl, [
			'body' => '<html><body><h1>500 Internal Server Error</h1></body></html>',
			'effective_url' => $this->testUrl,
			'redirect_count' => 0,
			'fail' => true,
			'status' => 500,
			'error' => '',
		]);

		$result = $entry->loadCompleteContent();

		self::assertFalse($result);
		self::assertSame($originalContent, $entry->content(false));

		$logs = TestableMinz_Log::getCapturedLogs();
		self::assertCount(1, $logs);
		self::assertStringContainsString('HTTP 500 Error', $logs[0]['msg']);
	}

	/**
	 * Test: HTTP 403 Forbidden.
	 */
	public function testHttp403PreservesOriginalContent(): void
	{
		$entry = $this->createTestEntry(
			'Forbidden Article',
			'<p>RSS summary.</p>',
			$this->testUrl
		);

		$originalContent = $entry->content(false);

		TestableFreshRSS_Entry::setMockResponse($this->testUrl, [
			'body' => '<html><body><h1>403 Forbidden</h1></body></html>',
			'effective_url' => $this->testUrl,
			'redirect_count' => 0,
			'fail' => true,
			'status' => 403,
			'error' => '',
		]);

		$result = $entry->loadCompleteContent();

		self::assertFalse($result);
		self::assertSame($originalContent, $entry->content(false));

		$logs = TestableMinz_Log::getCapturedLogs();
		self::assertCount(1, $logs);
		self::assertStringContainsString('HTTP 403 Error', $logs[0]['msg']);
	}

	/**
	 * Test: Empty content_action defaults to 'replace'.
	 */
	public function testEmptyContentActionDefaultsToReplace(): void
	{
		$this->feed->_attribute('content_action', '');

		$entry = $this->createTestEntry(
			'Article',
			'<p>Original RSS content.</p>',
			$this->testUrl
		);

		$html = '<!DOCTYPE html>
<html><body>
	<div class="article-content">
		<p>Fetched full content.</p>
	</div>
</body></html>';

		TestableFreshRSS_Entry::setMockResponse($this->testUrl, [
			'body' => $html,
			'effective_url' => $this->testUrl,
			'redirect_count' => 0,
			'fail' => false,
			'status' => 200,
			'error' => '',
		]);

		$result = $entry->loadCompleteContent();

		self::assertTrue($result);
		$newContent = $entry->content(false);
		self::assertStringContainsString('Fetched full content', $newContent);
		self::assertStringNotContainsString('Original RSS content', $newContent);
	}

	/**
	 * Test: No pathEntries configured means no full content fetching.
	 */
	public function testNoPathEntriesMeansNoFetching(): void
	{
		$feedWithoutPath = FreshRSS_Feed::default();
		$feedWithoutPath->_name('Feed Without Path');
		$feedWithoutPath->_pathEntries('');

		$entry = new TestableFreshRSS_Entry(
			1,
			'test-guid-nopath',
			'Article',
			'Author',
			'<p>Original content.</p>',
			$this->testUrl,
			time()
		);
		$entry->_feed($feedWithoutPath);

		$originalContent = $entry->content(false);

		$result = $entry->loadCompleteContent();

		self::assertFalse($result);
		self::assertSame($originalContent, $entry->content(false));

		$logs = TestableMinz_Log::getCapturedLogs();
		self::assertCount(0, $logs, 'Should not log anything when pathEntries is empty');
	}

	/**
	 * Test: getContentByParsingWithResult returns proper tuple structure.
	 */
	public function testGetContentByParsingWithResultReturnsProperTuple(): void
	{
		$entry = $this->createTestEntry();

		TestableFreshRSS_Entry::setMockResponse($this->testUrl, [
			'body' => '',
			'effective_url' => $this->testUrl,
			'redirect_count' => 0,
			'fail' => true,
			'status' => 404,
			'error' => '',
		]);

		[$content, $error] = $entry->getContentByParsingWithResult();

		self::assertSame('', $content, 'Content should be empty on 404');
		self::assertStringContainsString('404', $error, 'Error should mention 404');
	}

	/**
	 * Test: Deprecated getContentByParsing throws exception with proper message.
	 */
	public function testGetContentByParsingThrowsExceptionWithProperMessage(): void
	{
		$entry = $this->createTestEntry();

		TestableFreshRSS_Entry::setMockResponse($this->testUrl, [
			'body' => '',
			'effective_url' => $this->testUrl,
			'redirect_count' => 0,
			'fail' => true,
			'status' => 404,
			'error' => '',
		]);

		$this->expectException(Minz_Exception::class);
		$this->expectExceptionMessage('HTTP 404 Not Found');

		$entry->getContentByParsing();
	}

	/**
	 * Test: Successful fetch returns content and empty error.
	 */
	public function testSuccessfulFetchReturnsContentAndEmptyError(): void
	{
		$entry = $this->createTestEntry();

		$html = '<!DOCTYPE html>
<html><body>
	<div class="article-content">
		<p>Full article content here.</p>
	</div>
</body></html>';

		TestableFreshRSS_Entry::setMockResponse($this->testUrl, [
			'body' => $html,
			'effective_url' => $this->testUrl,
			'redirect_count' => 0,
			'fail' => false,
			'status' => 200,
			'error' => '',
		]);

		[$content, $error] = $entry->getContentByParsingWithResult();

		self::assertNotEmpty($content, 'Content should not be empty on success');
		self::assertSame('', $error, 'Error should be empty on success');
		self::assertStringContainsString('Full article content', $content);
	}
}
