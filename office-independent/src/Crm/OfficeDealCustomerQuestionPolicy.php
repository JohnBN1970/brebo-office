<?php
declare(strict_types=1);
namespace Brebo\Office\Crm;

use DomainException;
require_once __DIR__.'/OfficeDealQuestionnaire.php';

/** The external draft may contain only explicitly published questions and answers.
 * It cannot set CRM fields, document references, credit decisions or technical release.
 */
final class OfficeDealCustomerQuestionPolicy
{
    public static function snapshot(array $categories,array $dealData): array
    {
        $base=OfficeDealQuestionnaire::customerQuestions($categories,$dealData);
        $follow=[];
        if (isset($base['q_mjop_sustainability'])) {
            $yes=OfficeDealQuestionnaire::customerQuestions($categories,array_replace($dealData,['q_mjop_sustainability'=>'yes']));
            foreach (['q_energy_docs','q_mjop_subsidy'] as $key) {
                if (isset($yes[$key])) $follow[$key]=$yes[$key];
                unset($base[$key]);
            }
        }
        // Never expose arbitrary Deal data, filenames, identifiers or notes.
        return ['base'=>$base,'sustainability_yes'=>$follow];
    }

    public static function visible(array $snapshot,array $answers): array
    {
        return ($answers['q_mjop_sustainability']??null)==='yes'
            ? $snapshot['base']+$snapshot['sustainability_yes'] : $snapshot['base'];
    }

    /** Partial drafts retain visible prior answers; hidden conditional answers are removed. */
    public static function patch(array $snapshot,array $previous,array $changes): array
    {
        if (count($changes)>64) throw new DomainException('invalid_customer_answers');
        $merged=$previous;
        // The conditional answer is evaluated before the follow-up fields.
        if (array_key_exists('q_mjop_sustainability',$changes)) {
            self::validateAnswer($snapshot['base']['q_mjop_sustainability']??null,$changes['q_mjop_sustainability']);
            $merged['q_mjop_sustainability']=$changes['q_mjop_sustainability'];
        }
        $visible=self::visible($snapshot,$merged);
        foreach ($changes as $key=>$value) {
            if (!is_string($key)) throw new DomainException('invalid_customer_answers');
            self::validateAnswer($visible[$key]??null,$value);
            $merged[$key]=trim($value);
        }
        return array_intersect_key($merged,$visible);
    }

    private static function validateAnswer(?array $question,mixed $value): void
    {
        if ($question===null||!is_string($value)||strlen($value)>2000||preg_match('//u',$value)!==1
            || ($question['type']==='choice'&&!array_key_exists($value,$question['options']))) {
            throw new DomainException('invalid_customer_answer');
        }
    }

    public static function projection(array $snapshot,array $answers,int $revision,?int $submittedAt,int $expiresAt): array
    {
        $visible=self::visible($snapshot,$answers);
        return [
            'questions'=>$visible,
            'answers'=>array_intersect_key($answers,$visible),
            'revision'=>$revision,
            'submitted'=>$submittedAt!==null,
            'expires_at'=>$expiresAt,
            // Explicitly false until private file upload is implemented and accepted.
            'uploads_available'=>false,
        ];
    }
}
