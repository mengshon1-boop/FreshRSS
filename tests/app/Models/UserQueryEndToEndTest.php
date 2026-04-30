<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;

require_once LIB_PATH . '/lib_date.php';

final class UserQueryEndToEndTest extends \PHPUnit\Framework\TestCase {

    private function simulateSearchBoxSearch(string $searchQuery): array {
        $booleanSearch = new FreshRSS_BooleanSearch($searchQuery);
        [$values, $sql] = FreshRSS_EntryDAOPGSQL::sqlBooleanSearch('e.', $booleanSearch);
        return [
            'toString' => $booleanSearch->toString(expandUserQueries: false),
            'sql' => $this->normalizeSql($sql),
            'values' => $values,
        ];
    }

    private function simulateSavedUserQuerySearch(string $originalSearchQuery): array {
        $userQuery = new FreshRSS_UserQuery(
            ['search' => $originalSearchQuery, 'name' => 'Test Saved Query'],
            [],
            []
        );
        
        $savedArray = $userQuery->toArray();
        
        self::assertArrayHasKey('search', $savedArray, "Saved user query must have 'search' key");
        
        $savedSearchString = $savedArray['search'];
        
        $restoredBooleanSearch = new FreshRSS_BooleanSearch($savedSearchString);
        [$values, $sql] = FreshRSS_EntryDAOPGSQL::sqlBooleanSearch('e.', $restoredBooleanSearch);
        
        return [
            'toString' => $restoredBooleanSearch->toString(expandUserQueries: false),
            'savedSearchString' => $savedSearchString,
            'sql' => $this->normalizeSql($sql),
            'values' => $values,
        ];
    }

    private function normalizeSql(string $sql): string {
        $sql = preg_replace('/\s+/', ' ', trim($sql)) ?? '';
        $sql = str_replace(['`', '"'], '', $sql);
        return $sql;
    }

    #[DataProvider('provideEndToEndSearchScenarios')]
    public function testOriginalSearchVsSavedUserQuerySameResults(
        string $searchQuery,
        string $expectedSavedSearchString
    ): void {
        $originalResult = $this->simulateSearchBoxSearch($searchQuery);
        $savedResult = $this->simulateSavedUserQuerySearch($searchQuery);

        self::assertSame(
            $expectedSavedSearchString,
            $savedResult['savedSearchString'],
            "Saved search string mismatch for: $searchQuery\n" .
            "Expected: $expectedSavedSearchString\n" .
            "Actual:   {$savedResult['savedSearchString']}"
        );

        self::assertSame(
            $originalResult['sql'],
            $savedResult['sql'],
            "SQL mismatch after save/restore for: $searchQuery\n" .
            "Original: {$originalResult['sql']}\n" .
            "Saved:    {$savedResult['sql']}"
        );

        self::assertSame(
            $originalResult['values'],
            $savedResult['values'],
            "SQL values mismatch after save/restore for: $searchQuery\n" .
            "Original values: " . json_encode($originalResult['values']) . "\n" .
            "Saved values:    " . json_encode($savedResult['values'])
        );
    }

    #[DataProvider('provideEndToEndSearchScenarios')]
    public function testSearchRoundTripPropertyPreservation(
        string $searchQuery,
        string $expectedSavedSearchString
    ): void {
        $search1 = new FreshRSS_Search($searchQuery);
        $toString = $search1->__toString();
        
        $search2 = new FreshRSS_Search($toString);

        self::assertSame(
            $search1->getIntitle(),
            $search2->getIntitle(),
            "intitle mismatch for: $searchQuery"
        );
        self::assertSame(
            $search1->getAuthor(),
            $search2->getAuthor(),
            "author mismatch for: $searchQuery"
        );
        self::assertSame(
            $search1->getTags(),
            $search2->getTags(),
            "tags mismatch for: $searchQuery"
        );
        self::assertSame(
            $search1->getInurl(),
            $search2->getInurl(),
            "inurl mismatch for: $searchQuery"
        );
    }

    #[DataProvider('provideNestedUserQueryScenarios')]
    public function testNestedUserQueryExpansion(
        array $savedQueries,
        string $referenceSearch,
        string $directSearch
    ): void {
        $previousUserConf = FreshRSS_Context::hasUserConf() ? FreshRSS_Context::userConf() : null;
        $newUserConf = $previousUserConf instanceof FreshRSS_UserConfiguration
            ? clone $previousUserConf
            : clone FreshRSS_UserConfiguration::default();
        $newUserConf->queries = $savedQueries;
        FreshRSS_Context::setUserConf($newUserConf);

        try {
            $directResult = $this->simulateSearchBoxSearch($directSearch);
            $referenceResult = $this->simulateSearchBoxSearch($referenceSearch);

            self::assertSame(
                $directResult['sql'],
                $referenceResult['sql'],
                "SQL mismatch when expanding nested user query\n" .
                "Direct search:   $directSearch\n" .
                "Reference:       $referenceSearch\n" .
                "Direct SQL:      {$directResult['sql']}\n" .
                "Reference SQL:   {$referenceResult['sql']}"
            );

            self::assertSame(
                $directResult['values'],
                $referenceResult['values'],
                "SQL values mismatch when expanding nested user query\n" .
                "Direct values: " . json_encode($directResult['values']) . "\n" .
                "Reference values: " . json_encode($referenceResult['values'])
            );
        } finally {
            FreshRSS_Context::setUserConf($previousUserConf);
        }
    }

    public function testMultipleInurlOperatorsFixed(): void {
        $search = new FreshRSS_Search('inurl:example.com inurl:test.org');
        $inurl = $search->getInurl(true);
        
        self::assertSame(
            ['example.com', 'test.org'],
            $inurl,
            "Multiple inurl operators should be merged, not overwritten"
        );

        $toString = $search->__toString();
        self::assertStringContainsString('inurl:"example.com"', $toString);
        self::assertStringContainsString('inurl:"test.org"', $toString);
    }

    public function testMultipleNegativeInurlOperatorsFixed(): void {
        $search = new FreshRSS_Search('-inurl:spam.com -inurl:ads.org');
        $notInurl = $search->getNotInurl(true);
        
        self::assertSame(
            ['spam.com', 'ads.org'],
            $notInurl,
            "Multiple -inurl operators should be merged, not overwritten"
        );

        $toString = $search->__toString();
        self::assertStringContainsString('-inurl:"spam.com"', $toString);
        self::assertStringContainsString('-inurl:"ads.org"', $toString);
    }

    public static function provideEndToEndSearchScenarios(): array {
        return [
            'intitle with spaces (double quotes)' => [
                'intitle:"hello world article"',
                'intitle:"hello world article"',
            ],
            'intitle with spaces (single quotes)' => [
                "intitle:'test title here'",
                'intitle:"test title here"',
            ],
            'intitle with embedded single quote' => [
                'intitle:"don\'t miss this"',
                'intitle:"don\'t miss this"',
            ],
            'intitle with escaped double quotes' => [
                'intitle:"say \"hello\" world"',
                'intitle:"say \"hello\" world"',
            ],

            'author with spaces (double quotes)' => [
                'author:"John Michael Doe"',
                'author:"John Michael Doe"',
            ],
            'author with spaces (single quotes)' => [
                "author:'Jane Marie Smith'",
                'author:"Jane Marie Smith"',
            ],
            'author with special chars' => [
                'author:"/u/Alice The Great"',
                'author:"/u/Alice The Great"',
            ],

            'tag with spaces (double quotes)' => [
                '#"my important tag"',
                '#"my important tag"',
            ],
            'tag with spaces (single quotes)' => [
                "#'another test tag'",
                '#"another test tag"',
            ],
            'tag with plus for spaces' => [
                '#my+awesome+tag',
                '#"my awesome tag"',
            ],

            'inurl with spaces (double quotes)' => [
                'inurl:"/path with spaces here/"',
                'inurl:"/path with spaces here/"',
            ],
            'inurl with spaces (single quotes)' => [
                "inurl:'/another path with spaces/'",
                'inurl:"/another path with spaces/"',
            ],
            'inurl full URL with colon and slashes' => [
                'inurl:https://example.com/blog/posts/2024/',
                'inurl:"https://example.com/blog/posts/2024/"',
            ],
            'inurl URL with encoded spaces' => [
                'inurl:"https://example.com/path%20with%20spaces/"',
                'inurl:"https://example.com/path%20with%20spaces/"',
            ],

            'combined: all four operators with spaces' => [
                'intitle:"my test article" author:"John Doe" #"important tag" inurl:"/blog/2024/"',
                'intitle:"my test article" author:"John Doe" inurl:"/blog/2024/" #"important tag"',
            ],

            'negative: all four operators with spaces' => [
                '-intitle:"spam article" -author:"Bad Author" -#"spam tag" -inurl:"/spam/"',
                '-intitle:"spam article" -author:"Bad Author" -inurl:"/spam/" -#"spam tag"',
            ],

            'multiple intitle operators' => [
                'intitle:first intitle:"second term"',
                'intitle:first intitle:"second term"',
            ],
            'multiple author operators' => [
                'author:Alice author:"Bob Smith"',
                'author:Alice author:"Bob Smith"',
            ],
            'multiple tag operators' => [
                '#tag1 #"second tag"',
                '#tag1 #"second tag"',
            ],
            'multiple inurl operators (fixed bug)' => [
                'inurl:example.com inurl:"test path"',
                'inurl:"example.com" inurl:"test path"',
            ],

            'OR with quoted terms' => [
                'intitle:"hello world" OR intitle:"foo bar"',
                'intitle:"hello world" OR intitle:"foo bar"',
            ],

            'complex: mixed with parentheses' => [
                '(intitle:"test title" OR author:"test author") #"important tag"',
                '(intitle:"test title" OR author:"test author") #"important tag"',
            ],

            'mixed: quoted and unquoted' => [
                'intitle:"hello world" simple search term',
                'intitle:"hello world" simple search term',
            ],

            'complex: all operators combined' => [
                'intitle:"2024 review" author:"Tech Reviewer" #"tech review" inurl:"/reviews/2024/" "great article"',
                'intitle:"2024 review" author:"Tech Reviewer" inurl:"/reviews/2024/" #"tech review" "great article"',
            ],
        ];
    }

    public static function provideNestedUserQueryScenarios(): array {
        return [
            'nested intitle with spaces' => [
                [
                    ['search' => 'intitle:"hello world article"', 'name' => 'Hello World Query'],
                ],
                'search:"Hello World Query"',
                'intitle:"hello world article"',
            ],
            'nested author with spaces' => [
                [
                    ['search' => 'author:"John Michael Doe"', 'name' => 'John Query'],
                ],
                'search:"John Query"',
                'author:"John Michael Doe"',
            ],
            'nested tag with spaces' => [
                [
                    ['search' => '#"my important tag"', 'name' => 'Tag Query'],
                ],
                'search:"Tag Query"',
                '#"my important tag"',
            ],
            'nested inurl with spaces' => [
                [
                    ['search' => 'inurl:"/path with spaces here/"', 'name' => 'URL Query'],
                ],
                'search:"URL Query"',
                'inurl:"/path with spaces here/"',
            ],
            'nested combined query' => [
                [
                    ['search' => 'intitle:"test article" author:"John Doe" #"test tag" inurl:"/test/"', 'name' => 'Combined Query'],
                ],
                'search:"Combined Query"',
                'intitle:"test article" author:"John Doe" #"test tag" inurl:"/test/"',
            ],
            'nested query name with spaces' => [
                [
                    ['search' => 'intitle:test', 'name' => 'My Query Name With Spaces'],
                ],
                'search:"My Query Name With Spaces"',
                'intitle:test',
            ],
            'nested query name with OR' => [
                [
                    ['search' => 'author:Alice', 'name' => 'A or B Query'],
                ],
                'search:"A or B Query"',
                'author:Alice',
            ],
            'nested query name with parentheses' => [
                [
                    ['search' => '#tag', 'name' => '(Test Query)'],
                ],
                'search:"(Test Query)"',
                '#tag',
            ],

            'multiple nested queries' => [
                [
                    ['search' => 'intitle:"hello world"', 'name' => 'First Query'],
                    ['search' => 'author:"John Doe"', 'name' => 'Second Query'],
                ],
                'search:"First Query" OR search:"Second Query"',
                'intitle:"hello world" OR author:"John Doe"',
            ],
        ];
    }
}
