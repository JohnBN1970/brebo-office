<?php
declare(strict_types=1);

namespace Brebo\Office\Documents;

final class OfficeReportDraftValidator
{
    public static function validate(array $draft): void
    {
        if (($draft['schema_version']??null)!==1
            || ($draft['status']??null)!=='draft'
            || !is_array($draft['chapters']??null)) {
            throw new \InvalidArgumentException('invalid_report_draft');
        }

        if (array_key_exists('title',$draft)) {
            if (!is_string($draft['title'])
                || trim($draft['title'])===''
                || strlen($draft['title'])>200) {
                throw new \InvalidArgumentException('invalid_report_title');
            }
        }

        if (array_key_exists('report_type',$draft)) {
            if (!is_string($draft['report_type'])) {
                throw new \InvalidArgumentException('invalid_report_type');
            }
            OfficeReportTemplates::get($draft['report_type']);
        }

        $ids=[];
        $types=[
            'text','photo','annotation','table',
            'chart','risk_matrix','cost_estimate','page_break'
        ];

        foreach ($draft['chapters'] as $chapter) {
            if (!is_array($chapter)
                || !is_string($chapter['id']??null)
                || $chapter['id']===''
                || !is_string($chapter['title']??null)
                || !is_array($chapter['blocks']??null)) {
                throw new \InvalidArgumentException('invalid_report_chapter');
            }

            if (isset($ids[$chapter['id']])) {
                throw new \InvalidArgumentException('duplicate_report_id');
            }

            $ids[$chapter['id']]=true;

            foreach ($chapter['blocks'] as $block) {
                if (!is_array($block)
                    || !is_string($block['id']??null)
                    || $block['id']===''
                    || !in_array($block['type']??null,$types,true)
                    || !is_array($block['data']??null)) {
                    throw new \InvalidArgumentException('invalid_report_block');
                }

                if (isset($ids[$block['id']])) {
                    throw new \InvalidArgumentException('duplicate_report_id');
                }

                if (in_array($block['type'],['photo','annotation'],true) && array_key_exists('size',$block['data']) && !in_array($block['data']['size'],['small','medium','large'],true)) throw new \InvalidArgumentException('invalid_photo_size');
                if (in_array($block['type'],['photo','annotation'],true) && array_key_exists('crop',$block['data'])) {
                    $crop=$block['data']['crop'];
                    if (!is_array($crop) || count($crop)!==4) throw new \InvalidArgumentException('invalid_photo_crop');
                    foreach (['left','top','right','bottom'] as $key) {
                        if (!array_key_exists($key,$crop) || !is_int($crop[$key]) || $crop[$key]<0 || $crop[$key]>100) throw new \InvalidArgumentException('invalid_photo_crop');
                    }
                    if ($crop['left'] >= $crop['right'] || $crop['top'] >= $crop['bottom']) throw new \InvalidArgumentException('invalid_photo_crop');
                }
                if ($block['type']==='text') {
                    $data=$block['data'];
                    if (isset($data['style']) && !in_array($data['style'],['normal','heading'],true)) throw new \InvalidArgumentException('invalid_text_style');
                    foreach (['bold','italic','underline'] as $flag) {
                        if (array_key_exists($flag,$data) && !is_bool($data[$flag])) throw new \InvalidArgumentException('invalid_text_format');
                    }
                }
                $ids[$block['id']]=true;
            }
        }
    }
}
