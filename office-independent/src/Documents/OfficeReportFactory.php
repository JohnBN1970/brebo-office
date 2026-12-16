<?php
declare(strict_types=1);

namespace Brebo\Office\Documents;

final class OfficeReportFactory
{
    public static function create(
        string $title,
        string $type
    ): array {
        $title=trim($title);

        if ($title==='' || strlen($title)>200) {
            throw new \InvalidArgumentException(
                'invalid_report_title'
            );
        }

        $template=OfficeReportTemplates::get($type);
        $chapters=[];

        foreach ($template['chapters'] as $name) {
            $chapters[]=[
                'id'=>'chapter-'.bin2hex(random_bytes(16)),
                'title'=>$name,
                'blocks'=>[]
            ];
        }

        return [
            'schema_version'=>1,
            'status'=>'draft',
            'title'=>$title,
            'report_type'=>$type,
            'chapters'=>$chapters
        ];
    }
}
