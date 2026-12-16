<?php

declare(strict_types=1);

namespace anvildev\craftkickback\tests\Unit\Gql;

use anvildev\craftkickback\gql\queries\KickbackQuery;
use PHPUnit\Framework\TestCase;

/**
 * #17: each Kickback GraphQL query must need its `kickback.<type>:read` scope.
 *
 * getQueries() builds GraphQL types, which needs a Craft app, so these tests
 * read the source. tests/integration-live/gql-scope.sh runs real queries
 * against the dev site.
 */
class SchemaScopeTest extends TestCase
{
    private const QUERY_FILE = __DIR__ . '/../../../src/gql/queries/KickbackQuery.php';
    private const PLUGIN_FILE = __DIR__ . '/../../../src/KickBack.php';
    private const HELPER_FILE = __DIR__ . '/../../../src/gql/GqlSchemaHelper.php';

    public function testEveryQueryHasAScope(): void
    {
        $defined = $this->definedQueries();

        $this->assertCount(14, $defined);
        $this->assertSame(
            [],
            array_values(array_diff($defined, array_keys(KickbackQuery::QUERY_SCOPES))),
            'Every query in definitions() needs an entry in QUERY_SCOPES',
        );
        $this->assertSame(
            [],
            array_values(array_diff(array_keys(KickbackQuery::QUERY_SCOPES), $defined)),
            'QUERY_SCOPES must not name a query that does not exist',
        );
    }

    public function testEveryScopeIsRegistered(): void
    {
        $source = (string)file_get_contents(self::PLUGIN_FILE);
        $this->assertMatchesRegularExpression(
            '/foreach \(\[([^\]]+)\] as \$type\) \{\s*\$scopes\["kickback\.\{\$type\}:read"\]/',
            $source,
        );
        preg_match('/foreach \(\[([^\]]+)\] as \$type\) \{\s*\$scopes\["kickback/', $source, $m);
        preg_match_all("/'([a-zA-Z]+)'/", $m[1], $registered);

        foreach (array_unique(KickbackQuery::QUERY_SCOPES) as $type) {
            $this->assertContains($type, $registered[1], "kickback.$type:read must be a registered schema component");
        }
    }

    public function testScopeTypesMatchTheQueries(): void
    {
        $expected = [
            'kickbackAffiliates' => 'affiliates',
            'kickbackAffiliate' => 'affiliates',
            'kickbackPrograms' => 'programs',
            'kickbackProgram' => 'programs',
            'kickbackReferrals' => 'referrals',
            'kickbackReferral' => 'referrals',
            'kickbackCommissions' => 'commissions',
            'kickbackCommission' => 'commissions',
            'kickbackPayouts' => 'payouts',
            'kickbackPayout' => 'payouts',
            'kickbackAffiliateGroups' => 'affiliateGroups',
            'kickbackAffiliateGroup' => 'affiliateGroups',
            'kickbackCommissionRules' => 'commissionRules',
            'kickbackCommissionRule' => 'commissionRules',
        ];

        $this->assertSame($expected, KickbackQuery::QUERY_SCOPES);
    }

    public function testGetQueriesSkipsQueriesWithoutTheScope(): void
    {
        $body = $this->methodBody((string)file_get_contents(self::QUERY_FILE), 'getQueries');

        $this->assertMatchesRegularExpression(
            '/if \(\$checkToken && !GqlSchemaHelper::canRead\(\$type\)\) \{\s*continue;/',
            $body,
        );
    }

    public function testEveryResolverChecksTheScopeAgain(): void
    {
        $body = $this->methodBody((string)file_get_contents(self::QUERY_FILE), 'getQueries');

        $this->assertMatchesRegularExpression(
            '/\$definition\[\'resolve\'\] = static function\(\.\.\.\$args\) use \(\$resolve, \$type, \$name\) \{\s*if \(!GqlSchemaHelper::canRead\(\$type\)\) \{\s*throw new UserError/',
            $body,
        );
        $this->assertStringContainsString('return $resolve(...$args);', $body);
    }

    public function testCanReadUsesCraftsSchemaCheck(): void
    {
        $body = $this->methodBody((string)file_get_contents(self::HELPER_FILE), 'canRead');

        $this->assertStringContainsString("Gql::canSchema(\"kickback.{\$type}\", 'read')", $body);
    }

    public function testSingleAffiliateHidesInactiveAffiliatesFromThePublicSchema(): void
    {
        $source = (string)file_get_contents(self::QUERY_FILE);
        $this->assertSame(1, preg_match("/'kickbackAffiliate' => \[(.*?)\n            \],/s", $source, $m));

        $this->assertMatchesRegularExpression(
            '/if \(GqlSchemaHelper::isPublicSchema\(\)\) \{\s*\$query->affiliateStatus\(AffiliateElement::STATUS_ACTIVE\);\s*\}\s*return \$query->one\(\);/',
            $m[1],
        );
    }

    /**
     * @return string[]
     */
    private function definedQueries(): array
    {
        $body = $this->methodBody((string)file_get_contents(self::QUERY_FILE), 'definitions');
        preg_match_all("/^            '(kickback[A-Za-z]+)' => \[/m", $body, $m);

        return $m[1];
    }

    private function methodBody(string $source, string $method): string
    {
        $start = strpos($source, "function {$method}(");
        $this->assertNotFalse($start, "$method() not found");
        $next = strpos($source, "\n    public static function ", $start + 1);
        $nextPrivate = strpos($source, "\n    private static function ", $start + 1);
        $ends = array_filter([$next, $nextPrivate], static fn($p) => $p !== false);

        return substr($source, $start, $ends ? min($ends) - $start : null);
    }
}
