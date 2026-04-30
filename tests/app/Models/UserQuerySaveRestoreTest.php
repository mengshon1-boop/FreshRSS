<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;

require_once LIB_PATH . '/lib_date.php';

final class UserQuerySaveRestoreTest extends \PHPUnit\Framework\TestCase {

    #[DataProvider('provideRealWorldSearchQueries')]
    public function testOriginalSearchVsSavedUserQueryProducesSameSql(
        string $originalSearch,
        string $expectedSavedSearch
    ): void {
        $booleanSearchOriginal = new FreshRSS_BooleanSearch($originalSearch);
        [$valuesOriginal, $sqlOriginal] = FreshRSS_EntryDAOPGSQL::sqlBooleanSearch('e.', $booleanSearchOriginal);
        
        $userQuery = new FreshRSS_UserQuery(
            ['search' => $originalSearch, 'name' => 'Test Query'],
            [],
            []
        );
        
        $savedArray = $userQuery->toArray();
        self::assertArrayHasKey('search', $savedArray, "search key must exist in saved array");
        
        $savedSearch = $savedArray['search'];
        self::assertSame($expectedSavedSearch, $savedSearch, "Saved search string mismatch");
        
        $restoredQuery = new FreshRSS_UserQuery(
            ['search' => $savedSearch],
            [],
            []
        );
        $restoredArray = $restoredQuery->toArray();
        
        $booleanSearchRestored = new FreshRSS_BooleanSearch($savedSearch);
        [$valuesRestored, $sqlRestored] = FreshRSS_EntryDAOPGSQL::sqlBooleanSearch('e.', $booleanSearchRestored);
        
        $sqlOriginalNormalized = preg_replace('/\s+/', ' ', trim($sqlOriginal)) ?? '';
        $sqlRestoredNormalized = preg_replace('/\s+/', ' ', trim($sqlRestored)) ?? '';
        
        self::assertSame(
            $sqlOriginalNormalized,
            $sqlRestoredNormalized,
            "SQL mismatch after save/restore for: $originalSearch\n" .
            "Original: $sqlOriginalNormalized\n" .
            "Restored: $sqlRestoredNormalized"
        );
        
        self::assertSame(
            $valuesOriginal,
            $valuesRestored,
            "SQL values mismatch after save/restore for: $originalSearch"
        );
    }

    #[DataProvider('provideRealWorldSearchQueries')]
    public function testSearchRoundTripPreservesAllProperties(
        string $originalSearch,
        string $expectedSavedSearch
    ): void {
        $search1 = new FreshRSS_Search($originalSearch);
        $toString = $search1->__toString();
        
        $search2 = new FreshRSS_Search($toString);
        
        self::assertSame(
            $search1->getIntitle(),
            $search2->getIntitle(),
            "intitle mismatch for: $originalSearch"
        );
        self::assertSame(
            $search1->getAuthor(),
            $search2->getAuthor(),
            "author mismatch for: $originalSearch"
        );
        self::assertSame(
            $search1->getTags(),
            $search2->getTags(),
            "tags mismatch for: $originalSearch"
        );
        self::assertSame(
            $search1->getInurl(),
            $search2->getInurl(),
            "inurl mismatch for: $originalSearch"
        );
        self::assertSame(
            $search1->getSearch(),
            $search2->getSearch(),
            "general search mismatch for: $originalSearch"
        );
    }

    #[DataProvider('provideRealWorldSearchQueries')]
    public function testUserQueryExpansionWithSpacesInNestedQuery(
        string $originalSearch,
        string $expectedSavedSearch
    ): void {
        $previousUserConf = FreshRSS_Context::hasUserConf() ? FreshRSS_Context::userConf() : null;
        $newUserConf = $previousUserConf instanceof FreshRSS_UserConfiguration
            ? clone $previousUserConf
            : clone FreshRSS_UserConfiguration::default();
        
        $newUserConf->queries = [
            ['search' => $originalSearch, 'name' => 'My Saved Query'],
        ];
        FreshRSS_Context::setUserConf($newUserConf);

        try {
            $searchByReference = 'search:"My Saved Query"';
            
            $booleanSearchDirect = new FreshRSS_BooleanSearch($originalSearch);
            [$valuesDirect, $sqlDirect] = FreshRSS_EntryDAOPGSQL::sqlBooleanSearch('e.', $booleanSearchDirect);
            
            $booleanSearchByRef = new FreshRSS_BooleanSearch($searchByReference);
            [$valuesByRef, $sqlByRef] = FreshRSS_EntryDAOPGSQL::sqlBooleanSearch('e.', $booleanSearchByRef);
            
            $sqlDirectNormalized = preg_replace('/\s+/', ' ', trim($sqlDirect)) ?? '';
            $sqlByRefNormalized = preg_replace('/\s+/', ' ', trim($sqlByRef)) ?? '';
            
            self::assertSame(
                $sqlDirectNormalized,
                $sqlByRefNormalized,
                "SQL mismatch when expanding saved query '$originalSearch'\n" .
                "Direct:  $sqlDirectNormalized\n" .
                "By Ref:  $sqlByRefNormalized"
            );
            
            self::assertSame(
                $valuesDirect,
                $valuesByRef,
                "SQL values mismatch when expanding saved query: $originalSearch"
            );
        } finally {
            FreshRSS_Context::setUserConf($previousUserConf);
        }
    }

    public function testMultipleInurlOperators(): void {
        $search = new FreshRSS_Search('inurl:example.com inurl:test.org');
        
        $inurl = $search->getInurl(true);
        self::assertSame(['example.com', 'test.org'], $inurl, "Multiple inurl operators should be merged");
        
        $toString = $search->__toString();
        self::assertStringContainsString('inurl:"example.com"', $toString);
        self::assertStringContainsString('inurl:"test.org"', $toString);
    }

    public function testMultipleNegativeInurlOperators(): void {
        $search = new FreshRSS_Search('-inurl:spam.com -inurl:ads.org');
        
        $notInurl = $search->getNotInurl(true);
        self::assertSame(['spam.com', 'ads.org'], $notInurl, "Multiple -inurl operators should be merged");
        
        $toString = $search->__toString();
        self::assertStringContainsString('-inurl:"spam.com"', $toString);
        self::assertStringContainsString('-inurl:"ads.org"', $toString);
    }

    public static function provideRealWorldSearchQueries(): array {
        return [
            'intitle with spaces' => [
                'intitle:"hello world"',
                'intitle:"hello world"',
            ],
            'intitle single quotes' => [
                "intitle:'foo bar'",
                'intitle:"foo bar"',
            ],
            'intitle with special chars' => [
                'intitle:"test: with / slashes and \' quotes"',
                'intitle:"test: with / slashes and \' quotes"',
            ],

            'author with spaces' => [
                'author:"John Doe"',
                'author:"John Doe"',
            ],
            'author single quotes' => [
                "author:'Jane Smith'",
                'author:"Jane Smith"',
            ],
            'author with special chars' => [
                'author:"/u/Alice with spaces"',
                'author:"/u/Alice with spaces"',
            ],

            'tag with spaces' => [
                '#"my tag"',
                '#"my tag"',
            ],
            'tag single quotes' => [
                "#'another tag'",
                '#"another tag"',
            ],
            'tag plus sign for spaces' => [
                '#my+tag',
                '#"my tag"',
            ],

            'inurl with spaces' => [
                'inurl:"/path with spaces/"',
                'inurl:"/path with spaces/"',
            ],
            'inurl single quotes' => [
                "inurl:'/another path/'",
                'inurl:"/another path/"',
            ],
            'inurl full URL with colon and slashes' => [
                'inurl:https://example.com/path/to/page',
                'inurl:"https://example.com/path/to/page"',
            ],

            'combined: all four operators with spaces' => [
                'intitle:"my article" author:"John Doe" #"important tag" inurl:"/blog/posts/"',
                'intitle:"my article" author:"John Doe" inurl:"/blog/posts/" #"important tag"',
            ],

            'negative: all four operators with spaces' => [
                '-intitle:"spam title" -author:"Bad Author" -#"spam tag" -inurl:"/spam/"',
                '-intitle:"spam title" -author:"Bad Author" -inurl:"/spam/" -#"spam tag"',
            ],

            'OR with quoted terms' => [
                'intitle:"hello world" OR intitle:"foo bar"',
                'intitle:"hello world" OR intitle:"foo bar"',
            ],

            'parentheses with quoted terms' => [
                '(intitle:"hello world" author:"John Doe")',
                'intitle:"hello world" author:"John Doe"',
            ],

            'complex: mixed operators with OR' => [
                '(intitle:"test title" OR author:"test author") #"test tag"',
                '(intitle:"test title" OR author:"test author") #"test tag"',
            ],

            'multiple intitle operators' => [
                'intitle:first intitle:second',
                'intitle:first intitle:second',
            ],
            'multiple intitle with quotes' => [
                'intitle:"first term" intitle:"second term"',
                'intitle:"first term" intitle:"second term"',
            ],

            'multiple inurl operators (fixed bug)' => [
                'inurl:example.com inurl:test.org',
                'inurl:"example.com" inurl:"test.org"',
            ],
            'multiple inurl with quotes' => [
                'inurl:"first path" inurl:"second path"',
                'inurl:"first path" inurl:"second path"',
            ],

            'embedded double quotes escaped' => [
                'intitle:"say \"hello\" world"',
                'intitle:"say \"hello\" world"',
            ],

            'mixed: quoted and unquoted terms' => [
                'intitle:"hello world" simple term',
                'intitle:"hello world" simple term',
            ],
        ];
    }

    #[DataProvider('provideUserQueryNameEdgeCases')]
    public function testUserQueryNameWithSpecialCharsExpandsCorrectly(
        array $savedQueries,
        string $referenceSearch,
        string $expectedExpanded
    ): void {
        $previousUserConf = FreshRSS_Context::hasUserConf() ? FreshRSS_Context::userConf() : null;
        $newUserConf = $previousUserConf instanceof FreshRSS_UserConfiguration
            ? clone $previousUserConf
            : clone FreshRSS_UserConfiguration::default();
        $newUserConf->queries = $savedQueries;
        FreshRSS_Context::setUserConf($newUserConf);

        try {
            $booleanSearch = new FreshRSS_BooleanSearch($referenceSearch);
            $actualExpanded = $booleanSearch->toString();

            self::assertSame(
                $expectedExpanded,
                $actualExpanded,
                "Query expansion mismatch for reference: $referenceSearch"
            );

            $booleanSearchExpected = new FreshRSS_BooleanSearch($expectedExpanded);
            [$valuesExpected, $sqlExpected] = FreshRSS_EntryDAOPGSQL::sqlBooleanSearch('e.', $booleanSearchExpected);
            [$valuesActual, $sqlActual] = FreshRSS_EntryDAOPGSQL::sqlBooleanSearch('e.', $booleanSearch);

            $sqlExpectedNormalized = preg_replace('/\s+/', ' ', trim($sqlExpected)) ?? '';
            $sqlActualNormalized = preg_replace('/\s+/', ' ', trim($sqlActual)) ?? '';

            self::assertSame(
                $sqlExpectedNormalized,
                $sqlActualNormalized,
                "SQL mismatch after expansion"
            );
        } finally {
            FreshRSS_Context::setUserConf($previousUserConf);
        }
    }

    public static function provideUserQueryNameEdgeCases(): array {
        return [
            'name with spaces' => [
                [
                    ['search' => 'intitle:"hello world"', 'name' => 'My Query'],
                ],
                'search:"My Query"',
                'intitle:"hello world"',
            ],
            'name with OR literal' => [
                [
                    ['search' => 'author:Alice', 'name' => 'A or B'],
                ],
                'search:"A or B"',
                'author:Alice',
            ],
            'name with parentheses' => [
                [
                    ['search' => 'inurl:example.com', 'name' => '(Test Query)'],
                ],
                'search:"(Test Query)"',
                'inurl:"example.com"',
            ],
            'name with quotes' => [
                [
                    ['search' => '#tag', 'name' => 'Query "Name"'],
                ],
                'search:"Query \"Name\""',
                '#tag',
            ],
        ];
    }
}
