<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;

require_once LIB_PATH . '/lib_date.php';

final class UserQuerySaveRestoreTest extends \PHPUnit\Framework\TestCase {

    #[DataProvider('provideSearchWithSpaces')]
    public function testSearchToStringPreservesQuotesForSpaces(string $input, string $expectedToString): void {
        $search = new FreshRSS_Search($input);
        $actualToString = $search->__toString();
        self::assertSame($expectedToString, $actualToString, "Original: $input");
    }

    #[DataProvider('provideSearchWithSpaces')]
    public function testSearchReParsingGivesSameResult(string $input, string $expectedToString): void {
        $search1 = new FreshRSS_Search($input);
        $toString = $search1->__toString();
        
        $search2 = new FreshRSS_Search($toString);
        
        self::assertSame($search1->getIntitle(), $search2->getIntitle(), "intitle mismatch for: $input");
        self::assertSame($search1->getAuthor(), $search2->getAuthor(), "author mismatch for: $input");
        self::assertSame($search1->getTags(), $search2->getTags(), "tags mismatch for: $input");
        self::assertSame($search1->getInurl(), $search2->getInurl(), "inurl mismatch for: $input");
        self::assertSame($search1->getSearch(), $search2->getSearch(), "search mismatch for: $input");
    }

    #[DataProvider('provideSearchWithSpaces')]
    public function testBooleanSearchToStringPreservesQuotes(string $input, string $expectedToString): void {
        $booleanSearch = new FreshRSS_BooleanSearch($input);
        $toStringExpanded = $booleanSearch->toString();
        $toStringNotExpanded = $booleanSearch->toString(expandUserQueries: false);
        
        $search1 = new FreshRSS_Search($input);
        $expected = $search1->__toString();
        
        self::assertSame($expected, $toStringExpanded, "BooleanSearch toString (expanded) mismatch for: $input");
        self::assertSame($expected, $toStringNotExpanded, "BooleanSearch toString (not expanded) mismatch for: $input");
    }

    #[DataProvider('provideSearchWithSpaces')]
    public function testUserQuerySaveRestore(string $input, string $expectedToString): void {
        $queryData = ['search' => $input, 'name' => 'Test Query'];
        $userQuery = new FreshRSS_UserQuery($queryData, [], []);
        
        $savedArray = $userQuery->toArray();
        self::assertArrayHasKey('search', $savedArray, "search key should exist in saved array");
        
        $savedSearch = $savedArray['search'];
        
        $restoredQuery = new FreshRSS_UserQuery(['search' => $savedSearch], [], []);
        $restoredArray = $restoredQuery->toArray();
        
        $search1 = new FreshRSS_Search($input);
        $search2 = new FreshRSS_Search($savedSearch);
        
        self::assertSame($search1->getIntitle(), $search2->getIntitle(), "intitle mismatch after save/restore for: $input");
        self::assertSame($search1->getAuthor(), $search2->getAuthor(), "author mismatch after save/restore for: $input");
        self::assertSame($search1->getTags(), $search2->getTags(), "tags mismatch after save/restore for: $input");
        self::assertSame($search1->getInurl(), $search2->getInurl(), "inurl mismatch after save/restore for: $input");
        self::assertSame($search1->getSearch(), $search2->getSearch(), "search mismatch after save/restore for: $input");
    }

    #[DataProvider('provideSearchWithSpaces')]
    public function testSqlBooleanSearchConsistency(string $input, string $expectedToString): void {
        $booleanSearch1 = new FreshRSS_BooleanSearch($input);
        [$values1, $sql1] = FreshRSS_EntryDAOPGSQL::sqlBooleanSearch('e.', $booleanSearch1);
        
        $toString = $booleanSearch1->toString(expandUserQueries: false);
        $booleanSearch2 = new FreshRSS_BooleanSearch($toString);
        [$values2, $sql2] = FreshRSS_EntryDAOPGSQL::sqlBooleanSearch('e.', $booleanSearch2);
        
        $sql1 = preg_replace('/\s+/', ' ', trim($sql1)) ?? '';
        $sql2 = preg_replace('/\s+/', ' ', trim($sql2)) ?? '';
        
        self::assertSame($sql1, $sql2, "SQL mismatch after save/restore for: $input");
        self::assertSame($values1, $values2, "SQL values mismatch after save/restore for: $input");
    }

    public static function provideSearchWithSpaces(): array {
        return [
            'intitle with spaces double quotes' => [
                'intitle:"hello world"',
                'intitle:"hello world"',
            ],
            'intitle with spaces single quotes' => [
                "intitle:'hello world'",
                'intitle:"hello world"',
            ],
            'intitle with spaces and special chars' => [
                'intitle:"test: with / slashes and \' quotes"',
                'intitle:"test: with / slashes and \' quotes"',
            ],
            'intitle with embedded double quotes' => [
                'intitle:"say \"hello\" world"',
                'intitle:"say \"hello\" world"',
            ],

            'author with spaces double quotes' => [
                'author:"John Doe"',
                'author:"John Doe"',
            ],
            'author with spaces single quotes' => [
                "author:'Jane Smith'",
                'author:"Jane Smith"',
            ],
            'author with spaces and special chars' => [
                'author:"/u/Alice with spaces"',
                'author:"/u/Alice with spaces"',
            ],

            'tag with spaces double quotes' => [
                '#"my tag"',
                '#"my tag"',
            ],
            'tag with spaces single quotes' => [
                "#'another tag'",
                '#"another tag"',
            ],
            'tag with spaces and special chars' => [
                '#"tag: with / special chars"',
                '#"tag: with / special chars"',
            ],

            'inurl with spaces double quotes' => [
                'inurl:"/path with spaces/"',
                'inurl:"/path with spaces/"',
            ],
            'inurl with spaces single quotes' => [
                "inurl:'/another path/'",
                'inurl:"/another path/"',
            ],
            'inurl with full URL containing spaces' => [
                'inurl:"https://example.com/path with spaces/page.html"',
                'inurl:"https://example.com/path with spaces/page.html"',
            ],

            'combined: intitle and author with spaces' => [
                'intitle:"hello world" author:"John Doe"',
                'intitle:"hello world" author:"John Doe"',
            ],
            'combined: all operators with spaces' => [
                'intitle:"test title" author:"test author" #"test tag" inurl:"test url"',
                'intitle:"test title" author:"test author" inurl:"test url" #"test tag"',
            ],

            'quoted general search with spaces' => [
                '"hello world"',
                '"hello world"',
            ],
            'mixed: quoted and unquoted' => [
                'intitle:"hello world" simple',
                'intitle:"hello world" simple',
            ],

            'negative intitle with spaces' => [
                '-intitle:"exclude this"',
                '-intitle:"exclude this"',
            ],
            'negative author with spaces' => [
                '-author:"Not Me"',
                '-author:"Not Me"',
            ],
            'negative tag with spaces' => [
                '-#"not this tag"',
                '-#"not this tag"',
            ],
            'negative inurl with spaces' => [
                '-inurl:"/exclude this path/"',
                '-inurl:"/exclude this path/"',
            ],

            'OR with quoted terms' => [
                'intitle:"hello world" OR intitle:"foo bar"',
                'intitle:"hello world" OR intitle:"foo bar"',
            ],
            'parentheses with quoted terms' => [
                '(intitle:"hello world" author:"John Doe")',
                'intitle:"hello world" author:"John Doe"',
            ],

            'inurl without quotes but with colon and slash' => [
                'inurl:https://example.com',
                'inurl:"https://example.com"',
            ],
            'inurl without quotes with path' => [
                'inurl:https://example.com/path/to/page',
                'inurl:"https://example.com/path/to/page"',
            ],

            'tag with plus sign for spaces' => [
                '#my+tag',
                '#"my tag"',
            ],
            'tag with multiple plus signs' => [
                '#my+awesome+tag',
                '#"my awesome tag"',
            ],

            'complex: all operators mixed' => [
                'intitle:"hello world" author:"John Doe" #"my tag" inurl:https://example.com/path general',
                'intitle:"hello world" author:"John Doe" inurl:"https://example.com/path" #"my tag" general',
            ],

            'negative with unquoted URL' => [
                '-inurl:https://example.com',
                '-inurl:"https://example.com"',
            ],
        ];
    }

    #[DataProvider('provideUserQueryExpansionWithSpaces')]
    public function testUserQueryExpansionWithSpaces(
        array $queries, 
        string $input, 
        string $expectedNotExpanded,
        string $expectedExpanded
    ): void {
        $previousUserConf = FreshRSS_Context::hasUserConf() ? FreshRSS_Context::userConf() : null;
        $newUserConf = $previousUserConf instanceof FreshRSS_UserConfiguration 
            ? clone $previousUserConf 
            : clone FreshRSS_UserConfiguration::default();
        $newUserConf->queries = $queries;
        FreshRSS_Context::setUserConf($newUserConf);

        try {
            $booleanSearch = new FreshRSS_BooleanSearch($input);
            $actualNotExpanded = $booleanSearch->toString(expandUserQueries: false);
            $actualExpanded = $booleanSearch->toString();

            self::assertSame($expectedNotExpanded, $actualNotExpanded, "Not expanded mismatch");
            self::assertSame($expectedExpanded, $actualExpanded, "Expanded mismatch");

            $searchExpanded = new FreshRSS_Search($expectedExpanded);
            $searchActual = new FreshRSS_Search($actualExpanded);

            self::assertSame($searchExpanded->getIntitle(), $searchActual->getIntitle(), "intitle mismatch after expansion");
            self::assertSame($searchExpanded->getAuthor(), $searchActual->getAuthor(), "author mismatch after expansion");
            self::assertSame($searchExpanded->getTags(), $searchActual->getTags(), "tags mismatch after expansion");
            self::assertSame($searchExpanded->getInurl(), $searchActual->getInurl(), "inurl mismatch after expansion");
        } finally {
            FreshRSS_Context::setUserConf($previousUserConf);
        }
    }

    public static function provideUserQueryExpansionWithSpaces(): array {
        return [
            'user query with intitle containing spaces' => [
                [
                    ['search' => 'intitle:"hello world"', 'name' => 'Hello Query'],
                ],
                'search:"Hello Query"',
                'search:"Hello Query"',
                'intitle:"hello world"',
            ],
            'user query with author containing spaces' => [
                [
                    ['search' => 'author:"John Doe"', 'name' => 'John Query'],
                ],
                'search:"John Query"',
                'search:"John Query"',
                'author:"John Doe"',
            ],
            'user query with tag containing spaces' => [
                [
                    ['search' => '#"my tag"', 'name' => 'Tag Query'],
                ],
                'search:"Tag Query"',
                'search:"Tag Query"',
                '#"my tag"',
            ],
            'user query with inurl containing spaces' => [
                [
                    ['search' => 'inurl:"/path with spaces/"', 'name' => 'URL Query'],
                ],
                'search:"URL Query"',
                'search:"URL Query"',
                'inurl:"/path with spaces/"',
            ],
            'user query name containing spaces' => [
                [
                    ['search' => 'intitle:test', 'name' => 'My Query Name'],
                ],
                'search:"My Query Name"',
                'search:"My Query Name"',
                'intitle:test',
            ],
            'user query with name containing OR' => [
                [
                    ['search' => 'intitle:test', 'name' => 'A or B'],
                ],
                'search:"A or B"',
                'search:"A or B"',
                'intitle:test',
            ],
        ];
    }
}
