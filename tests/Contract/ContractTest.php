<?php

declare(strict_types=1);

namespace Eip\Tests\Contract;

use Eip\Sync\InvalidOrder;
use Eip\Sync\OrderMapper;
use Eip\Tests\Fixtures;
use JsonSchema\Constraints\Constraint;
use JsonSchema\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Contract tests: both sides of the integration are checked against the published schemas, so a
 * change that breaks a consumer fails here, not in production.
 */
final class ContractTest extends TestCase
{
    /** @return list<string> */
    private static function errors(mixed $data, string $schemaFile): array
    {
        $data = json_decode(json_encode($data, JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
        $schema = json_decode(Fixtures::raw($schemaFile), false, 512, JSON_THROW_ON_ERROR);
        $validator = new Validator();
        $validator->validate($data, $schema, Constraint::CHECK_MODE_NORMAL);

        return array_map(static fn (array $e): string => "{$e['property']}: {$e['message']}", $validator->getErrors());
    }

    /** @return iterable<array{string, string}> */
    public static function examples(): iterable
    {
        yield ['examples/order-placed.json', 'contracts/order-placed.v1.schema.json'];
        yield ['examples/order-placed.invalid-totals.json', 'contracts/order-placed.v1.schema.json'];
        yield ['examples/erp-sales-order.json', 'contracts/erp-sales-order.v1.schema.json'];
    }

    #[DataProvider('examples')]
    public function testExamplesMatchTheirSchemas(string $example, string $schema): void
    {
        self::assertSame([], self::errors(Fixtures::json($example), $schema));
    }

    public function testTheMapperProducesWhatTheErpContractAccepts(): void
    {
        $out = (new OrderMapper())->toErpSalesOrder(Fixtures::order());

        self::assertSame([], self::errors($out, 'contracts/erp-sales-order.v1.schema.json'));
    }

    public function testFloatsAreNotValidMinorUnits(): void
    {
        $event = Fixtures::json('examples/order-placed.json');
        $event['data']['order']['totals']['grand_total_minor'] = 785.55;

        self::assertNotSame([], self::errors($event, 'contracts/order-placed.v1.schema.json'));
    }

    public function testUnknownFieldsAreRejectedSoDriftIsNoticed(): void
    {
        $event = Fixtures::json('examples/order-placed.json');
        $event['data']['order']['gift_wrap'] = true;

        self::assertNotSame([], self::errors($event, 'contracts/order-placed.v1.schema.json'));
    }

    public function testASchemaValidPayloadCanStillBeWrong(): void
    {
        // The invalid-totals example passes the schema (types are fine) but its sums don't add
        // up. Schemas check shape; the mapper checks meaning. Both are needed.
        $this->expectException(InvalidOrder::class);
        (new OrderMapper())->toErpSalesOrder(Fixtures::json('examples/order-placed.invalid-totals.json')['data']['order']);
    }
}
