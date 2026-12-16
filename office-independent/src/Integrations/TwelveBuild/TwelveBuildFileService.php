<?php
declare(strict_types=1);

namespace Brebo\Office\Integrations\TwelveBuild;

use PDO;

/** Verify the latest invitation membership before and after the private read-only file fetch. */
final class TwelveBuildFileService
{
    /** @param callable(string,string):array $download */
    public function __construct(private readonly PDO $db,private readonly TwelveBuildInvitations $api,private readonly \Closure $download){}

    private function selected(string $invitation,string $revision,string $type,string $document): array
    {
        if($this->db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql'||$this->db->query('SELECT DATABASE()')->fetchColumn()!=='brebo_office_test')
            throw new \RuntimeException('TWELVEBUILD_FILE_TEST_DB_REQUIRED');
        $q=$this->db->prepare('SELECT i.external_id,i.source_last_updated,i.collection,i.seen_generation,d.payload_json
            FROM office_twelvebuild_invitations i JOIN office_twelvebuild_sync_state s ON s.id=1 AND s.generation=i.seen_generation
            JOIN office_twelvebuild_details d ON d.external_id=i.external_id AND d.source_last_updated=i.source_last_updated
                AND d.source_collection=i.collection AND d.seen_generation<=i.seen_generation
            WHERE i.external_id=? AND s.generation>0 AND d.seen_generation>0 AND s.last_success_at IS NOT NULL');
        $q->execute([$invitation]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if(!is_array($row)||$row['external_id']!==$invitation||$row['source_last_updated']!==$revision
            ||!is_string($row['payload_json']))throw new \DomainException('TWELVEBUILD_FILE_INVITATION_NOT_CURRENT');
        $payload=TwelveBuildDetailMapping::decode($row['payload_json']);
        if($payload['invitation']['id']!==$invitation||$payload['invitation']['lastUpdated']!==$revision)
            throw new \DomainException('TWELVEBUILD_FILE_REVISION_MISMATCH');
        $doc=TwelveBuildDocumentSelection::find($payload,$type,$document);
        if($doc===null)throw new \DomainException('TWELVEBUILD_FILE_NOT_LISTED');
        return ['generation'=>(string)$row['seen_generation'],'collection'=>$row['collection'],'doc'=>$doc,'invitation'=>$payload['invitation']];
    }

    /** Only the fixed file type/id comes from the request; never use provider path or arbitrary URL. */
    public function open(string $invitation,string $revision,string $type,string $document): array
    {
        if(!TwelveBuildDocumentSelection::validId($invitation)||!TwelveBuildDocumentSelection::validId($document)
            ||!TwelveBuildDocumentSelection::validType($type)||!preg_match('/^[0-9]{1,20}$/D',$revision))
            throw new \InvalidArgumentException('TWELVEBUILD_FILE_REQUEST_DENIED');
        $saved=$this->selected($invitation,$revision,$type,$document);
        $fresh=TwelveBuildDetailMapping::build($saved['invitation'],$this->api->projectDocuments($invitation),$this->api->communication($invitation));
        if(TwelveBuildDocumentSelection::find($fresh,$type,$document)!==$saved['doc'])
            throw new \DomainException('TWELVEBUILD_FILE_MEMBERSHIP_CHANGED');

        $data=($this->download)($type,$document);$stream=$data['stream']??null;
        if(!is_resource($stream))throw new \RuntimeException('TWELVEBUILD_FILE_STREAM_UNAVAILABLE');
        try{
            $size=TwelveBuildDocumentSelection::size($saved['doc']);
            if($size===null||($data['size']??null)!==$size||!rewind($stream))
                throw new \RuntimeException('TWELVEBUILD_FILE_SIZE_MISMATCH');
            $stat=fstat($stream);
            if(!is_array($stat)||$stat['size']!==$size)throw new \RuntimeException('TWELVEBUILD_FILE_SIZE_MISMATCH');
            $pdf=TwelveBuildDocumentSelection::pdf($saved['doc']);
            if($pdf&&fread($stream,5)!=='%PDF-')throw new \RuntimeException('TWELVEBUILD_FILE_PDF_MISMATCH');
            rewind($stream);
            if($this->selected($invitation,$revision,$type,$document)!==$saved)
                throw new \DomainException('TWELVEBUILD_FILE_SOURCE_CHANGED');
            return ['stream'=>$stream,'size'=>$size,'pdf'=>$pdf];
        }catch(\Throwable $error){fclose($stream);throw $error;}
    }
}
