<?php
declare(strict_types=1);
namespace Brebo\Office\Calculation {
    final class OfficeCalcCrmDraftLineRepository {
        public array $saved = [];
        public array $existing = [];
        public function list(...$args): array { return $this->existing; }
        public function save(...$args): void { $this->saved[] = $args; }
    }
    final class OfficeCalcDraftMaterialSource {
        public array $chosen = [];
        public function choose(string $actor, int $article, int $price, string $date): array {
            $this->chosen = [$actor,$article,$price,$date];
            return [
                'description'=>'Compriband 10 mm', 'unit'=>'m', 'unit_price'=>'2.5000',
                'price_source_type'=>'article','office_source_id'=>'31',
                'source_reference'=>'sales:price:77','source_supplier'=>'Jongeneel',
                'source_unit_price'=>'2.5000','source_price_date'=>'2026-12-01',
                'source_document_id'=>null,'source_details'=>'{}'
            ];
        }
    }
}
namespace {
    require_once dirname(__DIR__).'/src/Calculation/OfficeCalcRecipeMaterialWriter.php';
    $lines = new \Brebo\Office\Calculation\OfficeCalcCrmDraftLineRepository();
    $source = new \Brebo\Office\Calculation\OfficeCalcDraftMaterialSource();
    $writer = new \Brebo\Office\Calculation\OfficeCalcRecipeMaterialWriter($lines,$source);
    $rights = static fn(): bool => true;
    $writer->save(12,5,'recipe_band_1','rev-17',$rights,31,77,'2026-12-09','100.0000','m',88,3,7);
    if ($source->chosen !== ['5',31,77,'2026-12-09']) throw new \RuntimeException('Catalog lookup mismatch');
    $args = $lines->saved[0] ?? [];
    if (($args[0] ?? null)!==12 || ($args[3] ?? null)!=='material'
        || ($args[9] ?? null)!=='rev-17' || ($args[11] ?? null)!=='100.0000'
        || ($args[12] ?? null)!=='2.5000' || ($args[13] ?? null)!=='m'
        || ($args[14]['source_reference'] ?? null)!=='sales:price:77'
        || ($args[18] ?? null)!==88 || ($args[19] ?? null)!==3 || ($args[20] ?? null)!==7) {
        throw new \RuntimeException('Canonical save arguments mismatch');
    }
    // Explicitly fail when the expected exception is NOT thrown. The previous
    // catch also caught the test's own DomainException, causing false greens.
    $assertRejected = static function (callable $attempt, string $message): void {
        $rejected = false;
        try { $attempt(); } catch (\DomainException $expected) { $rejected = true; }
        if (!$rejected) throw new \RuntimeException($message);
    };
    $assertRejected(
        static fn() => $writer->save(12,5,'recipe_band_2','rev-17',$rights,31,77,'2026-12-09','1','st'),
        'Unit mismatch accepted'
    );
    $assertRejected(
        static fn() => $writer->save(12,5,'recipe_band_3','rev-17',$rights,31,77,'2026-12-09','0','m'),
        'Zero purchase quantity accepted'
    );
    $assertRejected(
        static fn() => $writer->save(12,5,'recipe_band_4',' ',$rights,31,77,'2026-12-09','1','m'),
        'Empty revision accepted'
    );
    $assertRejected(
        static fn() => $writer->save(12,5,'invalid line id','rev-17',$rights,31,77,'2026-12-09','1','m'),
        'Invalid line identifier accepted'
    );
    if (count($lines->saved)!==1) throw new \RuntimeException('Rejected material line was written');
    echo "Recipe material writer adapter: OK\n";
}
