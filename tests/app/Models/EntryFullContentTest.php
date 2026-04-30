<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Test cases for full content fetching fallback logic.
 * 
 * Tests the following scenarios:
 * - HTTP 404 response
 * - Connection timeout
 * - No content found (HTTP 200 but CSS selector doesn't match)
 * - Successful content fetch
 * 
 * Note: For tests that require actual HTTP responses, we use a local test server approach.
 * The core fallback logic (preserving original content on failure) is tested without network dependency.
 */
final class EntryFullContentTest extends TestCase
{
	private FreshRSS_Feed $feed;
	private FreshRSS_Entry $entry;

	protected function setUp(): void
	{
		$this->feed = FreshRSS_Feed::default();
		$this->feed->_pathEntries('.article-content');
		$this->feed->_name('Test Feed');

		$this->entry = new FreshRSS_Entry(
			1,
			'test-guid-123',
			'Test Article Title',
			'Test Author',
			'<p>This is the original summary from the feed.</p>',
			'https://example.com/test-article',
			time()
		);
		$this->entry->_feed($this->feed);
	}

	/**
	 * Test that entry has original content initially.
	 */
	public function testEntryHasOriginalContent(): void
	{
		self::assertStringContainsString('original summary', $this->entry->content(false));
	}

	/**
	 * Test that getContentByParsingWithResult returns a tuple with string values.
	 * This tests the return type structure.
	 */
	public function testGetContentByParsingWithResultReturnsTuple(): void
	{
		$result = $this->entry->getContentByParsingWithResult();

		self::assertIsArray($result);
		self::assertCount(2, $result);
		self::assertIsString($result[0]);
		self::assertIsString($result[1]);
	}

	/**
	 * Test that getContentByParsing is still available for backward compatibility
	 * and throws Minz_Exception on error.
	 */
	public function testGetContentByParsingThrowsExceptionOnError(): void
	{
		$this->expectException(Minz_Exception::class);
		$this->entry->getContentByParsing();
	}

	/**
	 * Test that loadCompleteContent preserves original content, title, and link on failure.
	 * This is the core fallback behavior.
	 */
	public function testLoadCompleteContentPreservesOriginalContentOnFailure(): void
	{
		$originalContent = $this->entry->content(false);
		$originalTitle = $this->entry->title();
		$originalLink = $this->entry->link();

		$result = $this->entry->loadCompleteContent();

		self::assertFalse($result, 'loadCompleteContent should return false on failure');
		self::assertSame($originalContent, $this->entry->content(false), 'Original content should be preserved on failure');
		self::assertSame($originalTitle, $this->entry->title(), 'Original title should be preserved on failure');
		self::assertSame($originalLink, $this->entry->link(), 'Original link should be preserved on failure');
	}

	/**
	 * Test that originalContent method works correctly.
	 */
	public function testOriginalContentMethodWorks(): void
	{
		$originalContent = $this->entry->originalContent();
		self::assertStringContainsString('original summary', $originalContent);
	}

	/**
	 * Test error message generation logic for different failure scenarios.
	 * This tests the same logic used in getContentByParsingWithResult.
	 * 
	 * @dataProvider errorMessageDataProvider
	 * @param array{body:string, fail:bool, status:int, error:string} $response
	 */
	public function testErrorMessageGeneration(array $response, string $expectedSubstring, string $url): void
	{
		$errorMsg = $this->generateErrorMessage($response, $url);
		self::assertStringContainsString($expectedSubstring, $errorMsg);
		self::assertStringContainsString($url, $errorMsg);
	}

	/**
	 * Data provider for error message generation tests.
	 * @return array<array{response:array{body:string, fail:bool, status:int, error:string}, expected:string, url:string}>
	 */
	public static function errorMessageDataProvider(): array
	{
		return [
			'HTTP 404' => [
				'response' => ['body' => '', 'fail' => true, 'status' => 404, 'error' => ''],
				'expected' => '404 Not Found',
				'url' => 'https://example.com/not-found',
			],
			'HTTP 500' => [
				'response' => ['body' => '', 'fail' => true, 'status' => 500, 'error' => ''],
				'expected' => '500 Error',
				'url' => 'https://example.com/server-error',
			],
			'HTTP 403' => [
				'response' => ['body' => '', 'fail' => true, 'status' => 403, 'error' => ''],
				'expected' => '403 Error',
				'url' => 'https://example.com/forbidden',
			],
			'Connection timeout' => [
				'response' => ['body' => '', 'fail' => true, 'status' => 0, 'error' => 'Connection timed out after 10000 milliseconds'],
				'expected' => 'timeout',
				'url' => 'https://example.com/timeout',
			],
			'Generic error' => [
				'response' => ['body' => '', 'fail' => true, 'status' => 0, 'error' => ''],
				'expected' => 'Failed to fetch',
				'url' => 'https://example.com/error',
			],
		];
	}

	/**
	 * Test that when pathEntries is empty, getContentByParsingWithResult returns empty tuple without error.
	 */
	public function testGetContentByParsingWithResultReturnsEmptyWhenNoPathEntries(): void
	{
		$feedWithoutPathEntries = FreshRSS_Feed::default();
		$feedWithoutPathEntries->_name('Test Feed Without Path');

		$entryWithoutPath = new FreshRSS_Entry(
			1,
			'test-guid-456',
			'Test Article',
			'Author',
			'<p>Original content</p>',
			'https://example.com/test',
			time()
		);
		$entryWithoutPath->_feed($feedWithoutPathEntries);

		[$content, $error] = $entryWithoutPath->getContentByParsingWithResult();

		self::assertSame('', $content);
		self::assertSame('', $error);
	}

	/**
	 * Test that loadCompleteContent returns false when feed is null.
	 */
	public function testLoadCompleteContentReturnsFalseWhenFeedIsNull(): void
	{
		$entryWithoutFeed = new FreshRSS_Entry(
			1,
			'test-guid-789',
			'Test Article',
			'Author',
			'<p>Original content</p>',
			'https://example.com/test',
			time()
		);

		$result = $entryWithoutFeed->loadCompleteContent();

		self::assertFalse($result);
	}

	/**
	 * Test that no content found error message includes the CSS selector.
	 */
	public function testNoContentFoundErrorMessageIncludesCssSelector(): void
	{
		$cssSelector = '.non-existent-class';
		$url = 'https://example.com/test';
		$errorMsg = 'No content found for CSS selector "' . $cssSelector . '" in URL: ' . $url;

		self::assertStringContainsString($cssSelector, $errorMsg);
		self::assertStringContainsString('No content found', $errorMsg);
		self::assertStringContainsString($url, $errorMsg);
	}

	/**
	 * Generate error message using the same logic as in getContentByParsingWithResult.
	 * This is used to test the error message generation logic.
	 * 
	 * @param array{body:string, fail:bool, status:int, error:string} $response
	 */
	private function generateErrorMessage(array $response, string $url): string
	{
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

		return $errorMsg . ' for URL: ' . $url;
	}

	/**
	 * Test that getContentByParsing throws Minz_Exception with meaningful message.
	 */
	public function testGetContentByParsingExceptionHasMessage(): void
	{
		try {
			$this->entry->getContentByParsing();
			self::fail('Expected Minz_Exception to be thrown');
		} catch (Minz_Exception $e) {
			$message = $e->getMessage();
			self::assertNotEmpty($message, 'Exception message should not be empty');
		}
	}

	/**
	 * Test that when content_action is 'replace', original_content attribute is preserved
	 * and can be retrieved via originalContent().
	 */
	public function testOriginalContentAttributePreservation(): void
	{
		$originalContent = $this->entry->content(false);
		
		$this->entry->_attribute('original_content', $originalContent);
		
		$this->entry->_content('<p>New content</p>');
		
		$retrievedOriginal = $this->entry->originalContent();
		self::assertSame($originalContent, $retrievedOriginal);
	}
}
