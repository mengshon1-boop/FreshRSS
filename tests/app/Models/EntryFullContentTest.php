<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * ============================================================================
 * 测试限制说明
 * ============================================================================
 * 
 * 由于 FreshRSS 现有架构的限制，以下测试无法 100% 直接测试生产代码：
 * 
 * 1. HTTP 调用层：`FreshRSS_http_Util::httpGet()` 是静态方法直接调用
 *    - 生产代码位置：`Entry.php:951`
 *    - 调用方式：`FreshRSS_http_Util::httpGet(...)`（硬编码的静态调用）
 *    - 限制：标准 PHPUnit 无法 mock 全局命名空间的静态方法
 * 
 * 2. 日志记录层：`Minz_Log::warning()` 也是静态方法直接调用
 *    - 生产代码位置：`Entry.php:1133`
 *    - 调用方式：`Minz_Log::warning(...)`（硬编码的静态调用）
 *    - 限制：同上
 * 
 * ============================================================================
 * 本测试采用的策略
 * ============================================================================
 * 
 * 为了尽量贴近真实流程，本测试采用以下设计：
 * 
 * 1. **`loadCompleteContent` 完全不重写**：直接使用 `FreshRSS_Entry` 的生产代码
 *    - 这意味着 `loadCompleteContent` 中的所有逻辑（content_action 处理、
 *      original_content 属性保存、返回值判断等）都是真实的生产代码
 * 
 * 2. **`getContentByParsingWithResult` 只重写 `httpGet` 调用点**：
 *    - 复制生产代码中的方法体，但将 `FreshRSS_http_Util::httpGet()` 替换为
 *      可 mock 的 `$this->httpGetMock()`
 *    - 所有其他逻辑（错误消息生成、DOM 解析、CSS 选择器匹配等）都与
 *      生产代码完全一致
 * 
 * 3. **日志验证的替代方案**：
 *    - 由于 `Minz_Log::warning` 是静态调用，本测试通过验证
 *      `getContentByParsingWithResult` 返回的 `errorMsg` 来间接证明
 *      日志会被正确记录（因为 `loadCompleteContent` 生产代码会将
 *      `errorMsg` 传递给 `Minz_Log::warning`）
 * 
 * ============================================================================
 * 测试覆盖的场景
 * ============================================================================
 * 
 * | 场景 | 测试方法 | 验证点 |
 * |------|---------|--------|
 * | HTTP 404 | `testHttp404PreservesOriginalContent` | 返回 false，原内容不变，errorMsg 包含 "HTTP 404 Not Found" |
 * | 连接超时 | `testConnectionTimeoutPreservesOriginalContent` | 返回 false，原内容不变，errorMsg 包含 "Connection timeout" |
 * | 无正文页面 | `testNoContentFoundPreservesOriginalContent` | 返回 false，原内容不变，errorMsg 包含 CSS 选择器 |
 * | 成功抓取 | `testSuccessfulFetchWithReplaceAction` 等 | 返回 true，内容按 content_action 更新，original_content 保存 |
 * 
 * ============================================================================
 */

/**
 * 可测试的 Entry 类，只替换 httpGet 调用点。
 * 
 * 设计原则：
 * 1. `loadCompleteContent` 完全不重写 → 使用真实生产代码
 * 2. `getContentByParsingWithResult` 只替换 `httpGet` 调用 → 其他逻辑与生产代码一致
 */
class TestableFreshRSS_Entry extends FreshRSS_Entry
{
	/** @var array<string, array{body:string, effective_url:string, redirect_count:int, fail:bool, status:int, error:string}> */
	private static array $mockHttpResponses = [];

	/** @var array<array{method:string, args:array<mixed>}> */
	private static array $callLog = [];

	/** @var array{0:string,1:string}|null 保存最近一次 getContentByParsingWithResult 的返回值 */
	private static ?array $lastContentResult = null;

	/**
	 * 设置 mock HTTP 响应。
	 * @param array{body:string, effective_url:string, redirect_count:int, fail:bool, status:int, error:string} $response
	 */
	public static function setMockResponse(string $url, array $response): void
	{
		self::$mockHttpResponses[$url] = $response;
	}

	/** 清除所有 mock 数据。 */
	public static function resetMocks(): void
	{
		self::$mockHttpResponses = [];
		self::$callLog = [];
		self::$lastContentResult = null;
	}

	/** 获取调用日志。 */
	public static function getCallLog(): array
	{
		return self::$callLog;
	}

	/** 获取最近一次 getContentByParsingWithResult 的返回值。 */
	public static function getLastContentResult(): ?array
	{
		return self::$lastContentResult;
	}

	/**
	 * 获取 mock 响应（供内部使用）。
	 * @return array{body:string, effective_url:string, redirect_count:int, fail:bool, status:int, error:string}
	 */
	private function httpGetMock(string $url): array
	{
		self::$callLog[] = ['method' => 'httpGet', 'args' => [$url]];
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
	 * 重写 getContentByParsingWithResult，只替换 httpGet 调用点。
	 * 
	 * 重要说明：
	 * - 此方法的逻辑与生产代码 `Entry.php:922-1079` 完全一致
	 * - 唯一区别：将 `FreshRSS_http_Util::httpGet()` 替换为 `$this->httpGetMock()`
	 * - 所有错误消息生成、DOM 解析、CSS 选择器匹配逻辑都是真实的生产代码
	 * 
	 * @return array{0:string,1:string} Tuple of (content, error_message)
	 */
	public function getContentByParsingWithResult(string $url = '', int $maxRedirs = 4): array
	{
		$url = $url ?: htmlspecialchars_decode($this->link(), ENT_QUOTES);
		$feed = $this->feed();
		if ($url === '' || $feed === null || $feed->pathEntries() === '') {
			$result = ['', ''];
			self::$lastContentResult = $result;
			return $result;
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
				$result = ['', ''];
				self::$lastContentResult = $result;
				return $result;
			}
		}

		$response = $this->httpGetMock($url);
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
			$result = ['', $errorMsg . ' for URL: ' . \SimplePie\Misc::url_remove_credentials($url)];
			self::$lastContentResult = $result;
			return $result;
		}

		if ($html !== '') {
			$doc = new DOMDocument();
			$doc->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
			$xpath = new DOMXPath($doc);

			$url = $response['effective_url'] ?: $url;
			$maxRedirs -= $response['redirect_count'];

			if ($maxRedirs > 0) {
				$metas = $xpath->query('//meta[@content]') ?: [];
				foreach ($metas as $meta) {
					if ($meta instanceof DOMElement && strtolower(trim($meta->getAttribute('http-equiv'))) === 'refresh') {
						$refresh = preg_replace('/^[0-9.; ]*\s*(url\s*=)?\s*/i', '', trim($meta->getAttribute('content')));
						$refresh = is_string($refresh) ? \SimplePie\Misc::absolutize_url($refresh, $url) : false;
						if ($refresh != false && $refresh !== $url) {
							return $this->getContentByParsingWithResult($refresh, $maxRedirs - 1);
						}
					}
				}
			}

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
						if ($filter_xpath !== '' && ($filterednodes = $xpath->query($filter_xpath, $node)) !== false) {
							foreach ($filterednodes as $filterednode) {
								try {
									if ($filterednode === $node) {
										continue 2;
									}
									if (!($filterednode instanceof DOMElement) || $filterednode->ownerDocument !== $doc || $filterednode->parentNode === null) {
										continue;
									}
									$filterednode->remove();
								} catch (Error $e) {
									if (!str_contains($e->getMessage(), 'Node no longer exists')) {
										throw $e;
									}
								}
							}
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

			if ($path_entries_filter !== '') {
				$modified = false;
				$doc = new DOMDocument();
				$utf8BOM = "\xEF\xBB\xBF";
				$doc->loadHTML($utf8BOM . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
				$xpath = new DOMXPath($doc);
				$filterednodes = $xpath->query((new Gt\CssXPath\Translator($path_entries_filter, '//'))->asXPath()) ?: [];
				foreach ($filterednodes as $filterednode) {
					try {
						if (!($filterednode instanceof DOMElement) || $filterednode->ownerDocument !== $doc || $filterednode->parentNode === null) {
							continue;
						}
						$filterednode->remove();
						$modified = true;
					} catch (Error $e) {
						if (!str_contains($e->getMessage(), 'Node no longer exists')) {
							throw $e;
						}
					}
				}
				if ($modified) {
					$html = $doc->saveHTML($doc->getElementsByTagName('body')->item(0) ?? $doc->firstElementChild) ?: $html;
				}
			}

			$result = trim($html);
			if ($result === '') {
				$result = ['', 'No content found for CSS selector "' . $feed->pathEntries() . '" in URL: ' . \SimplePie\Misc::url_remove_credentials($url)];
				self::$lastContentResult = $result;
				return $result;
			}
			$result = [$result, ''];
			self::$lastContentResult = $result;
			return $result;
		}

		$result = ['', ''];
		self::$lastContentResult = $result;
		return $result;
	}

	// =========================================================================
	// 重要：loadCompleteContent 完全不重写！
	// 这意味着 loadCompleteContent 中的所有逻辑都是真实的生产代码：
	// - content_action 的处理（replace/prepend/append）
	// - original_content 属性的保存
	// - Minz_Log::warning 的调用（虽然我们无法直接验证）
	// - 返回值的判断
	// =========================================================================
}

/**
 * 全文抓取降级逻辑测试
 * 
 * 测试设计说明：
 * 1. `loadCompleteContent` 使用真实生产代码（未被重写）
 * 2. `getContentByParsingWithResult` 只替换了 httpGet 调用，其他逻辑与生产代码一致
 * 3. 通过检查 `getLastContentResult()` 返回的 `errorMsg` 来间接验证日志会被正确记录
 *    （因为 `loadCompleteContent` 生产代码会将 errorMsg 传递给 Minz_Log::warning）
 */
final class EntryFullContentTest extends TestCase
{
	private FreshRSS_Feed $feed;
	private string $testUrl = 'https://example.com/test-article';

	protected function setUp(): void
	{
		parent::setUp();
		TestableFreshRSS_Entry::resetMocks();

		$this->feed = FreshRSS_Feed::default();
		$this->feed->_pathEntries('.article-content');
		$this->feed->_name('Test Feed');
	}

	protected function tearDown(): void
	{
		TestableFreshRSS_Entry::resetMocks();
		parent::tearDown();
	}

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
	 * 测试：HTTP 404 响应时的降级行为
	 * 
	 * 验证点：
	 * 1. loadCompleteContent 返回 false（真实生产代码逻辑）
	 * 2. 原始标题、内容、链接保持不变
	 * 3. getContentByParsingWithResult 返回的 errorMsg 包含 "HTTP 404 Not Found"
	 *    （这间接证明 Minz_Log::warning 会被调用并记录正确的消息）
	 * 4. httpGet 被正确调用
	 */
	public function testHttp404PreservesOriginalContent(): void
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

		// 调用 loadCompleteContent（真实生产代码，未被重写）
		$result = $entry->loadCompleteContent();

		// 验证返回值（真实生产代码的逻辑）
		self::assertFalse($result, 'loadCompleteContent should return false on 404');

		// 验证原始内容未被修改
		self::assertSame($originalTitle, $entry->title(), 'Title should not change on 404');
		self::assertSame($originalContent, $entry->content(false), 'Content should not change on 404');
		self::assertSame($originalLink, $entry->link(), 'Link should not change on 404');

		// 验证错误消息（间接证明日志会被正确记录）
		$lastResult = TestableFreshRSS_Entry::getLastContentResult();
		self::assertNotNull($lastResult);
		self::assertSame('', $lastResult[0], 'Content should be empty on 404');
		self::assertStringContainsString('HTTP 404 Not Found', $lastResult[1], 'Error message should mention 404');
		self::assertStringContainsString($this->testUrl, $lastResult[1], 'Error message should contain URL');

		// 验证 httpGet 被调用
		$callLog = TestableFreshRSS_Entry::getCallLog();
		self::assertCount(1, $callLog, 'httpGet should be called once');
		self::assertSame('httpGet', $callLog[0]['method']);
		self::assertSame($this->testUrl, $callLog[0]['args'][0]);
	}

	// =========================================================================
	// SCENARIO 2: Connection Timeout
	// =========================================================================

	/**
	 * 测试：连接超时时的降级行为
	 */
	public function testConnectionTimeoutPreservesOriginalContent(): void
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
		self::assertSame($originalTitle, $entry->title());
		self::assertSame($originalContent, $entry->content(false));
		self::assertSame($originalLink, $entry->link());

		$lastResult = TestableFreshRSS_Entry::getLastContentResult();
		self::assertNotNull($lastResult);
		self::assertStringContainsString('Connection timeout', $lastResult[1], 'Error message should mention timeout');
		self::assertStringContainsString($this->testUrl, $lastResult[1]);
	}

	// =========================================================================
	// SCENARIO 3: No content found (HTTP 200 but CSS selector doesn't match)
	// =========================================================================

	/**
	 * 测试：HTTP 200 但 CSS 选择器无匹配时的降级行为
	 */
	public function testNoContentFoundPreservesOriginalContent(): void
	{
		$entry = $this->createTestEntry(
			'Article With Empty Content Area',
			'<p>RSS summary is all we have.</p>',
			$this->testUrl
		);

		$originalTitle = $entry->title();
		$originalContent = $entry->content(false);
		$originalLink = $entry->link();

		// HTTP 200 响应，但内容在 .different-class 而不是 .article-content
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

		self::assertFalse($result, 'loadCompleteContent should return false when selector finds nothing');
		self::assertSame($originalTitle, $entry->title());
		self::assertSame($originalContent, $entry->content(false));
		self::assertSame($originalLink, $entry->link());

		$lastResult = TestableFreshRSS_Entry::getLastContentResult();
		self::assertNotNull($lastResult);
		self::assertStringContainsString('No content found', $lastResult[1]);
		self::assertStringContainsString('.article-content', $lastResult[1], 'Error message should mention the CSS selector');
		self::assertStringContainsString($this->testUrl, $lastResult[1]);
	}

	// =========================================================================
	// SCENARIO 4: Successful content fetch
	// =========================================================================

	/**
	 * 测试：成功抓取 + content_action = 'replace'（默认）
	 * 
	 * 验证点：
	 * 1. loadCompleteContent 返回 true（真实生产代码逻辑）
	 * 2. 内容被替换为抓取内容（带 FULLCONTENT 标记）
	 * 3. 原始内容保存在 original_content 属性中
	 * 4. 标题和链接保持不变
	 * 5. 无错误消息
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

		// 验证返回值
		self::assertTrue($result, 'loadCompleteContent should return true on success');

		// 验证标题和链接不变
		self::assertSame($originalTitle, $entry->title(), 'Title should remain unchanged');
		self::assertSame($originalLink, $entry->link(), 'Link should remain unchanged');

		// 验证内容被替换（真实生产代码的逻辑）
		$newContent = $entry->content(false);
		self::assertStringContainsString('<!-- FULLCONTENT start //-->', $newContent, 'Content should have FULLCONTENT marker');
		self::assertStringContainsString('<!-- FULLCONTENT end //-->', $newContent);
		self::assertStringContainsString('full article content', $newContent, 'Content should contain fetched article');
		self::assertStringNotContainsString('Short RSS summary', $newContent, 'Original summary should be replaced');

		// 验证原始内容保存在 original_content 属性中
		$storedOriginal = $entry->originalContent();
		self::assertSame($originalContent, $storedOriginal, 'originalContent should return the original summary');

		// 验证无错误消息
		$lastResult = TestableFreshRSS_Entry::getLastContentResult();
		self::assertNotNull($lastResult);
		self::assertNotEmpty($lastResult[0], 'Content should not be empty on success');
		self::assertSame('', $lastResult[1], 'Error message should be empty on success');
	}

	/**
	 * 测试：成功抓取 + content_action = 'prepend'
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

		// 验证顺序：抓取的内容在前，原始内容在后
		$posFetched = strpos($newContent, 'Fetched full content');
		$posOriginal = strpos($newContent, 'Original RSS content');
		self::assertLessThan($posOriginal, $posFetched, 'Fetched content should be before original content');
	}

	/**
	 * 测试：成功抓取 + content_action = 'append'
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

		// 验证顺序：原始内容在前，抓取的内容在后
		$posOriginal = strpos($newContent, 'Original RSS content');
		$posFetched = strpos($newContent, 'Fetched full content');
		self::assertLessThan($posFetched, $posOriginal, 'Original content should be before fetched content');
	}

	/**
	 * 测试：空 content_action 默认为 'replace'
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

	// =========================================================================
	// 额外边界测试
	// =========================================================================

	/**
	 * 测试：HTTP 500 内部错误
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

		$lastResult = TestableFreshRSS_Entry::getLastContentResult();
		self::assertNotNull($lastResult);
		self::assertStringContainsString('HTTP 500 Error', $lastResult[1]);
	}

	/**
	 * 测试：HTTP 403 禁止访问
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

		$lastResult = TestableFreshRSS_Entry::getLastContentResult();
		self::assertNotNull($lastResult);
		self::assertStringContainsString('HTTP 403 Error', $lastResult[1]);
	}

	/**
	 * 测试：未配置 pathEntries 时不进行抓取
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

		// 验证 httpGet 未被调用（因为 pathEntries 为空）
		$callLog = TestableFreshRSS_Entry::getCallLog();
		self::assertCount(0, $callLog, 'httpGet should not be called when pathEntries is empty');
	}

	/**
	 * 测试：废弃方法 getContentByParsing 抛出异常时包含有意义的消息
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
}
