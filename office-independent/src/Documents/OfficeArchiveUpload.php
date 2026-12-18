<?php
declare(strict_types=1);

namespace Brebo\Office\Documents;

use Closure;
use DomainException;
use RuntimeException;

/**
 * Private resumable staging only. No canonical document, project, knowledge,
 * cloud provider or worker side effect. Callers must authorize every request.
 */
final class OfficeArchiveUpload
{
    public const MAX_BYTES = 10 * 1024 ** 3;
    public const SCOPE_BYTES = 50 * 1024 ** 3;
    public const RESERVE_BYTES = 5 * 1024 ** 3;
    public const CHUNK_BYTES = 8 * 1024 ** 2;
    public const MAX_CALC_PREVIEW_BYTES = self::CHUNK_BYTES;
    private const INVENTORY_BUFFER = 512 * 1024 ** 2;
    private const INVENTORY_JOB_RESERVE = 215 * 1024 ** 2;
    private const DECISION_LIMIT = 12 * 1024 ** 2;
    private const MAX_DECISIONS = 6000;
    private const MAX_JOBS = 128;
    private const MAX_OPEN_PER_OWNER = 8;
    private string $root;

    public function __construct(string $root, private readonly ?Closure $freeSpace = null)
    {
        if (PHP_INT_SIZE < 8 || $root === '' || !str_starts_with($root, '/') || is_link($root))
            throw new RuntimeException('upload_storage_unavailable');
        $resolved = realpath($root);
        if ($resolved === false || $resolved === '/') throw new RuntimeException('upload_storage_unavailable');
        $this->root = $resolved;
        $this->privateDirectory($resolved);
        foreach ([$_SERVER['DOCUMENT_ROOT'] ?? '', dirname(__DIR__, 2)] as $forbidden) {
            if ($forbidden === '') continue;
            $path = realpath($forbidden);
            if ($path !== false && ($resolved === $path || str_starts_with($resolved, rtrim($path, '/').'/')))
                throw new RuntimeException('upload_storage_not_private');
        }
    }

    private function privateDirectory(string $path): void
    {
        clearstatcache(true, $path);
        if (is_link($path) || !is_dir($path) || (fileperms($path) & 0077) !== 0
            || !is_writable($path) || fileowner($path) !== fileowner($this->root))
            throw new RuntimeException('upload_storage_not_private');
        if (function_exists('posix_geteuid') && fileowner($path) !== posix_geteuid())
            throw new RuntimeException('upload_storage_not_private');
    }

    private function privateFile(string $path): void
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($stat === false || ($stat['mode'] & 0170000) !== 0100000
            || ($stat['mode'] & 0077) !== 0 || $stat['nlink'] !== 1
            || $stat['uid'] !== fileowner($this->root))
            throw new RuntimeException('upload_storage_corrupt');
    }

    private function owner(string $owner): void
    {
        if (!preg_match('/^[1-9][0-9]{0,18}$/D', $owner)) throw new DomainException('upload_owner_invalid');
    }

    private function locked(Closure $operation): mixed
    {
        $path = $this->root.'/.lock';
        if (is_link($path)) throw new RuntimeException('upload_storage_corrupt');
        $lock = @fopen($path, 'x+b');
        if ($lock !== false) {
            if (!chmod($path, 0600)) { fclose($lock); throw new RuntimeException('upload_storage_corrupt'); }
        } else {
            $this->privateFile($path);
            $lock = @fopen($path, 'r+b');
        }
        if ($lock === false) throw new RuntimeException('upload_storage_unavailable');
        try {
            if (!flock($lock, LOCK_EX)) throw new RuntimeException('upload_lock_unavailable');
            return $operation();
        } finally { flock($lock, LOCK_UN); fclose($lock); }
    }

    private function validName(string $name): bool
    {
        return strlen($name) <= 255 && !preg_match('/[\/\\\\\x00-\x1f\x7f]/', $name)
            && preg_match('/\.(?:zip|tar|tgz|tar\.gz|tar\.bz2|tar\.xz)$/iD', $name) === 1;
    }

    private function validCalcName(string $name): bool
    {
        return strlen($name) <= 255 && !preg_match('/[\/\\\\\x00-\x1f\x7f]/', $name)
            && preg_match('/\.calc$/iD', $name) === 1;
    }

    private function validSource(array $job): bool
    {
        if (!is_string($job['name']??null)) return false;
        if (!isset($job['kind'])) return $this->validName($job['name']);
        return $job['kind']==='calc_preview' && $this->validCalcName($job['name'])
            && is_int($job['deal_id']??null) && $job['deal_id']>0
            && is_int($job['deal_revision']??null) && $job['deal_revision']>0
            && is_int($job['size']??null) && $job['size']>=24 && $job['size']<=self::MAX_CALC_PREVIEW_BYTES;
    }

    private function load(string $id): array
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', $id)) throw new DomainException('upload_not_found');
        $dir = $this->root.'/'.$id;
        if (!is_dir($dir) || is_link($dir)) throw new DomainException('upload_not_found');
        $this->privateDirectory($dir);
        $meta = $dir.'/upload.json';
        $this->privateFile($meta);
        if (filesize($meta) > 262144) throw new RuntimeException('upload_storage_corrupt');
        $data = json_decode((string)file_get_contents($meta), true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($data) || ($data['id'] ?? null) !== $id
            || !is_string($data['owner'] ?? null) || !preg_match('/^[1-9][0-9]{0,18}$/D', $data['owner'])
            || !$this->validSource($data)
            || !is_int($data['size'] ?? null) || $data['size'] < 1 || $data['size'] > self::MAX_BYTES
            || !is_int($data['offset'] ?? null) || $data['offset'] < 0 || $data['offset'] > $data['size']
            || !is_int($data['created_at'] ?? null)
            || !in_array($data['state'] ?? null, ['receiving','received_unverified'], true)
            || ($data['state'] === 'received_unverified') !== ($data['offset'] === $data['size'])
            || ($data['offset'] !== $data['size'] && $data['offset'] % self::CHUNK_BYTES !== 0)
            || !is_array($data['hashes'] ?? null) || !array_is_list($data['hashes'])
            || count($data['hashes']) !== intdiv($data['offset'] + self::CHUNK_BYTES - 1, self::CHUNK_BYTES))
            throw new RuntimeException('upload_storage_corrupt');
        foreach ($data['hashes'] as $hash) if (!is_string($hash) || !preg_match('/^[a-f0-9]{64}$/D', $hash))
            throw new RuntimeException('upload_storage_corrupt');
        $this->privateFile($dir.'/archive.bin');
        $actual = filesize($dir.'/archive.bin');
        // A crash before publishing metadata can leave an uncommitted suffix.
        if ($actual === false || $actual < $data['offset'] || $actual > $data['size']
            || ($data['state'] === 'received_unverified' && $actual !== $data['size']))
            throw new RuntimeException('upload_storage_corrupt');
        return $data;
    }

    private function all(): array
    {
        $jobs = [];
        foreach (new \FilesystemIterator($this->root, \FilesystemIterator::SKIP_DOTS) as $entry) {
            $name = $entry->getFilename();
            if ($name === '.lock' || $name === '.inventory-worker.lock') {
                $this->privateFile($entry->getPathname()); continue;
            }
            if (!preg_match('/^[a-f0-9]{32}$/D', $name) || !$entry->isDir() || $entry->isLink())
                throw new RuntimeException('upload_storage_corrupt');
            if (count($jobs) >= self::MAX_JOBS) throw new RuntimeException('upload_job_limit');
            $jobs[] = $this->load($name);
        }
        return $jobs;
    }

    private function own(string $owner, string $id): array
    {
        $data = $this->load($id);
        if (!hash_equals($owner, $data['owner'])) throw new DomainException('upload_not_found');
        return $data;
    }

    private function capacity(array $jobs, int $additional): void
    {
        $remaining = $additional;
        foreach ($jobs as $job) $remaining += $job['size'] - $job['offset'];
        $free = $this->freeSpace !== null ? ($this->freeSpace)() : disk_free_space($this->root);
        if (!is_numeric($free) || $free < $remaining + self::RESERVE_BYTES + self::INVENTORY_BUFFER + 2 * self::CHUNK_BYTES)
            throw new DomainException('upload_insufficient_space');
    }

    private function persist(array $data): void
    {
        $dir = $this->root.'/'.$data['id'];
        $tmp = tempnam($dir, '.meta-');
        if ($tmp === false) throw new RuntimeException('upload_storage_unavailable');
        try {
            if (!chmod($tmp, 0600)) throw new RuntimeException('upload_storage_unavailable');
            $bytes = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            $f = fopen($tmp, 'wb');
            if ($f === false) throw new RuntimeException('upload_storage_unavailable');
            try {
                if (fwrite($f, $bytes) !== strlen($bytes) || !fflush($f) || !fsync($f))
                    throw new RuntimeException('upload_storage_unavailable');
            } finally { fclose($f); }
            if (!rename($tmp, $dir.'/upload.json')) throw new RuntimeException('upload_storage_unavailable');
        } finally { if (is_file($tmp)) @unlink($tmp); }
    }

    /** Read a bounded worker summary, never grant canonical import authority. */
    private function inventorySummary(array $job): array
    {
        if ($job['state'] !== 'received_unverified') return ['state'=>'not_received'];
        $path = $this->root.'/'.$job['id'].'/inventory-status.json';
        clearstatcache(true,$path);
        if (!file_exists($path) && !is_link($path)) return ['state'=>'awaiting_inventory'];
        try {
            $this->privateFile($path);
            if (filesize($path) > 65536) throw new RuntimeException('invalid_inventory');
            $r = json_decode((string)file_get_contents($path),true,12,JSON_THROW_ON_ERROR);
            if (!is_array($r) || ($r['contract']??null)!=='office-archive-upload-inventory-v1'
                || ($r['job_id']??null)!==$job['id'] || ($r['owner']??null)!==$job['owner']
                || ($r['bytes']??null)!==$job['size']
                || ($r['chunk_commitment']??null)!==hash('sha256',implode('',$job['hashes']))
                || ($r['canonical_records_created']??null)!==false || ($r['knowledge_approved']??null)!==false
                || !is_int($r['updated_at']??null)
                || !in_array($r['state']??null,['processing','blocked','inventory_ready','inventory_ready_with_errors','calc_preview_ready'],true))
                throw new RuntimeException('invalid_inventory');
            $isCalc=($job['kind']??null)==='calc_preview';
            if ($isCalc !== (($r['kind']??null)==='calc_preview')
                || ($isCalc && (($r['deal_id']??null)!==$job['deal_id'] || ($r['deal_revision']??null)!==$job['deal_revision']))
                || ($isCalc && str_starts_with($r['state'],'inventory_ready'))
                || (!$isCalc && $r['state']==='calc_preview_ready')) throw new RuntimeException('invalid_inventory');
            $out=['state'=>$r['state'],'updated_at'=>$r['updated_at']];
            if ($r['state']==='calc_preview_ready') {
                foreach (['source_sha256','source_manifest_sha256','review_sha256'] as $key) {
                    if (!is_string($r[$key]??null)||!preg_match('/^[a-f0-9]{64}$/D',$r[$key])) throw new RuntimeException('invalid_inventory');
                    $out[$key]=$r[$key];
                }
                foreach (['record_count','line_count'] as $key) {
                    if (!is_int($r[$key]??null)||$r[$key]<1||$r[$key]>10000) throw new RuntimeException('invalid_inventory');
                    $out[$key]=$r[$key];
                }
                if ($out['line_count']>$out['record_count'] || ($r['import_approved']??null)!==false
                    || ($r['structure_semantics_verified']??null)!==false || ($r['commercial_reconciled']??null)!==false)
                    throw new RuntimeException('invalid_inventory');
                if (!is_int($r['work_budget_line_count']??null)||$r['work_budget_line_count']<1
                    ||$r['work_budget_line_count']>5*$out['line_count']||($r['budget_persisted']??null)!==false)
                    throw new RuntimeException('invalid_inventory');
                $out['work_budget_line_count']=$r['work_budget_line_count'];
                if (($r['source_retained']??null)!==true || !hash_equals($out['source_sha256'],$job['hashes'][0]))
                    throw new RuntimeException('invalid_inventory');
                $out['source_retained']=true;
                foreach (['direct_total'=>8,'labor_hours'=>4,'sale_ex_vat'=>2,'vat_amount'=>2,'sale_incl_vat'=>2] as $key=>$scale) {
                    if (!is_string($r[$key]??null)||!preg_match('/^(?:0|[1-9][0-9]{0,17})\.[0-9]{'.$scale.'}$/D',$r[$key]))
                        throw new RuntimeException('invalid_inventory');
                    $out[$key]=$r[$key];
                }
                if (!extension_loaded('bcmath')||bccomp(bcadd($out['sale_ex_vat'],$out['vat_amount'],2),$out['sale_incl_vat'],2)!==0)
                    throw new RuntimeException('invalid_inventory');
                return $out;
            }
            if ($r['state']==='blocked') {
                $out['reason']=is_string($r['reason']??null)&&preg_match('/^(?:upload_inventory|calc_archive)_[a-z0-9_]{1,90}$/D',$r['reason'])?$r['reason']:'inventory_blocked';
            } elseif (str_starts_with($r['state'],'inventory_ready')) {
                foreach (['archive_sha256','manifest_sha256'] as $key) {
                    if (!is_string($r[$key]??null)||!preg_match('/^[a-f0-9]{64}$/D',$r[$key])) throw new RuntimeException('invalid_inventory');
                    $out[$key]=$r[$key];
                }
                foreach (['files','directories','calc_files','candidates','unassigned','unreadable','distinct_content'] as $key) {
                    if (!is_int($r[$key]??null)||$r[$key]<0||$r[$key]>640000) throw new RuntimeException('invalid_inventory');
                    $out[$key]=$r[$key];
                }
                foreach (['calc_files','unassigned','unreadable','distinct_content','candidates'] as $key)
                    if ($out[$key]>$out['files']) throw new RuntimeException('invalid_inventory');
                // Old inventory manifests remain usable as folder-only results.
                $out['content_scanned']=$r['content_scanned']??0;
                $out['content_pending']=$r['content_pending']??$out['files'];
                $out['site_address_observations']=$r['site_address_observations']??0;
                $out['document_index_sha256']=$r['document_index_sha256']??null;
                $out['prepared_documents']=$r['prepared_documents']??0;
                if (($out['document_index_sha256']!==null&&(!is_string($out['document_index_sha256'])||!preg_match('/^[a-f0-9]{64}$/D',$out['document_index_sha256'])))
                    ||!is_int($out['prepared_documents'])||$out['prepared_documents']<0||$out['prepared_documents']>128
                    ||$out['prepared_documents']>$out['files'])
                    throw new RuntimeException('invalid_inventory');
                $out['address_index_sha256']=$r['address_index_sha256']??null;
                if ($out['address_index_sha256']!==null && (!is_string($out['address_index_sha256']) || !preg_match('/^[a-f0-9]{64}$/D',$out['address_index_sha256']))) throw new RuntimeException('invalid_inventory');
                foreach (['content_scanned','content_pending','site_address_observations'] as $key)
                    if (!is_int($out[$key])||$out[$key]<0||$out[$key]>240000) throw new RuntimeException('invalid_inventory');
                if ($out['content_scanned']+$out['content_pending']!==$out['files']
                    ||$out['site_address_observations']>$out['content_scanned']*12)
                    throw new RuntimeException('invalid_inventory');
                $preview=$r['candidate_preview']??null;
                if (!is_array($preview)||!array_is_list($preview)||count($preview)>20||count($preview)>$out['candidates'])
                    throw new RuntimeException('invalid_inventory');
                $out['candidate_preview']=[];
                foreach ($preview as $candidate) {
                    if (!is_array($candidate)||!is_string($candidate['name']??null)||strlen($candidate['name'])>640
                        ||!is_int($candidate['files']??null)||$candidate['files']<0||$candidate['files']>$out['files'])
                        throw new RuntimeException('invalid_inventory');
                    $count=$candidate['site_hints']??0;
                    $hint=$candidate['first_site_hint']??null;
                    if (!is_int($count)||$count<0||$count>$out['site_address_observations']
                        ||($count===0)!==($hint===null)) throw new RuntimeException('invalid_inventory');
                    $cleanHint=null;
                    if ($hint!==null) {
                        $loc=$hint['locator']??null;
                        if (!is_array($hint)||!is_string($hint['value']??null)||strlen($hint['value'])>800
                            ||!is_string($hint['source_name']??null)||strlen($hint['source_name'])>640
                            ||!is_array($loc)||!in_array($loc['kind']??null,['page','paragraph','text'],true)
                            ||!is_int($loc['number']??null)||$loc['number']<1||$loc['number']>10000
                            ||!is_int($loc['line']??null)||$loc['line']<1||$loc['line']>1000000)
                            throw new RuntimeException('invalid_inventory');
                        $cleanHint=['value'=>$hint['value'],'source_name'=>$hint['source_name'],
                            'locator'=>['kind'=>$loc['kind'],'number'=>$loc['number'],'line'=>$loc['line']]];
                    }
                    $out['candidate_preview'][]=['name'=>$candidate['name'],'files'=>$candidate['files'],
                        'site_hints'=>$count,'first_site_hint'=>$cleanHint];
                }
            }
            return $out;
        } catch (\Throwable) {
            return ['state'=>'inventory_status_unavailable'];
        }
    }

    private function publicData(array $job, bool $hashes = false): array
    {
        $job['inventory']=$this->inventorySummary($job);
        unset($job['owner']);
        if (!$hashes) unset($job['hashes']);
        $job['chunk_bytes'] = self::CHUNK_BYTES;
        return $job;
    }

    public function list(string $owner): array
    {
        $this->owner($owner);
        return $this->locked(function () use ($owner) {
            $rows = array_filter($this->all(), static fn(array $job): bool => $job['owner'] === $owner && !isset($job['kind']));
            usort($rows, static fn(array $a, array $b): int => $b['created_at'] <=> $a['created_at']);
            return array_map(fn(array $job): array => $this->publicData($job), array_values($rows));
        });
    }

    /** A Deal only displays the owner's own source previews; never another Deal's files. */
    public function listCalcPreviews(string $owner, int $dealId): array
    {
        $this->owner($owner);
        if ($dealId<1) throw new DomainException('upload_invalid_deal');
        return $this->locked(function () use ($owner,$dealId) {
            $rows=array_filter($this->all(),static fn(array $job):bool=>$job['owner']===$owner
                && ($job['kind']??null)==='calc_preview' && $job['deal_id']===$dealId);
            usort($rows,static fn(array $a,array $b):int=>($b['created_at']<=>$a['created_at'])?:strcmp($b['id'],$a['id']));
            return array_map(fn(array $job):array=>$this->publicData($job),array_values($rows));
        });
    }

    /**
     * Trusted loader for the existing external-revision gate. Caller must
     * independently authenticate the owner, current Deal and CRM permissions.
     * Raw source evidence is never returned by any HTTP list/status route.
     */
    public function loadCalcPreviewEvidence(string $owner,int $dealId,int $revision,string $id,string $reviewSha,bool $confirmedUpload=false, ?array &$embeddedRevision=null): string
    {
        if ((PHP_SAPI!=='cli'&&!($confirmedUpload&&getenv('OFFICE_BASE_PATH')==='/office-test'
            &&getenv('OFFICE_TEST_CALC_EXTERNAL_PREVIEW_ENABLED')==='enabled'&&getenv('OFFICE_TEST_CALC_EXTERNAL_CONFIRM_ENABLED')==='enabled'))||$dealId<1||$revision<1||!preg_match('/^[a-f0-9]{64}$/D',$reviewSha))
            throw new DomainException('calc_review_cli_required');
        $this->owner($owner);
        return $this->inventoryLocked(function() use ($owner,$dealId,$revision,$id,$reviewSha,$confirmedUpload,&$embeddedRevision) {
            $job=$this->own($owner,$id);
            $r=$this->inventorySummary($job);
            if (($job['kind']??null)!=='calc_preview'||$job['deal_id']!==$dealId
                ||$job['deal_revision']!==$revision||$r['state']!=='calc_preview_ready'
                ||!hash_equals($r['review_sha256'],$reviewSha)) throw new DomainException('calc_review_scope_changed');
            $dir=$this->root.'/'.$id.'/calc-review';
            $package=$dir.'/package';
            $this->privateDirectory($dir);$this->privateDirectory($package);
            $check=function(string $path,int $limit,string $sha):int {
                $this->privateFile($path);
                $n=filesize($path);
                if (!is_int($n)||$n<1||$n>$limit||!hash_equals($sha,(string)hash_file('sha256',$path)))
                    throw new DomainException('calc_review_hash_changed');
                return $n;
            };
            $check($this->root.'/'.$id.'/archive.bin',self::MAX_CALC_PREVIEW_BYTES,$r['source_sha256']);
            $check($dir.'/evidence.json',8000000,$reviewSha);
            $raw=file_get_contents($dir.'/evidence.json');
            if (!is_string($raw)||!hash_equals($reviewSha,hash('sha256',$raw))) throw new DomainException('calc_review_hash_changed');
            $e=json_decode($raw,true,32,JSON_THROW_ON_ERROR);
            if (($e['contract']??null)!=='office-calc-access-structure-evidence-v1'
                ||($e['source_sha256']??null)!==$r['source_sha256']
                ||($e['source_manifest_sha256']??null)!==$r['source_manifest_sha256']
                ||($e['import_approved']??null)!==false||($e['canonical_import_performed']??null)!==false
                ||($e['structure_semantics_verified']??null)!==false)
                throw new DomainException('calc_review_invalid');
            $native=$e['native_candidate']??[];
            $tail=$native['source_commercial_evidence']??[];
            if (($native['source_sha256']??null)!==$r['source_sha256']
                ||($native['source_totals']['direct_total']??null)!==$r['direct_total']
                ||($native['source_totals']['labor_hours']??null)!==$r['labor_hours']
                ||($tail['sale_ex_vat_display']??null)!==$r['sale_ex_vat']
                ||($tail['vat_display']??null)!==$r['vat_amount']
                ||($tail['sale_incl_vat_display']??null)!==$r['sale_incl_vat']
                ||!is_array($e['records']??null)||count($e['records'])!==$r['record_count']
                ||!is_array($native['pairs']??null)||count($native['pairs'])!==$r['line_count'])
                throw new DomainException('calc_review_summary_changed');
            $check($package.'/manifest.json',2*1024**2,$r['source_manifest_sha256']);
            $manifest=file_get_contents($package.'/manifest.json');
            if (!is_string($manifest)||!hash_equals($r['source_manifest_sha256'],hash('sha256',$manifest)))
                throw new DomainException('calc_review_hash_changed');
            $m=json_decode($manifest,true,32,JSON_THROW_ON_ERROR);
            if (($m['contract']??null)!=='office-calc-access-review-v1'
                ||($m['source']['file']??null)!=='source.calc'||($m['source']['sha256']??null)!==$r['source_sha256']
                ||!is_array($m['tables']??null)||!array_is_list($m['tables'])||count($m['tables'])>200)
                throw new DomainException('calc_review_invalid');
            $total=$check($package.'/source.calc',self::MAX_CALC_PREVIEW_BYTES,$r['source_sha256']);
            $entries=['source.calc'=>true,'manifest.json'=>true];
            foreach ([$m['schema']??[],...$m['tables']] as $file) {
                $name=$file['file']??null;$sha=$file['sha256']??null;
                if (!is_string($name)||!preg_match('/^(?:schema-review\.txt|table-[0-9]{4}\.raw-csv)$/D',$name)
                    ||isset($entries[$name])||!is_string($sha)||!preg_match('/^[a-f0-9]{64}$/D',$sha))
                    throw new DomainException('calc_review_invalid');
                $bytes=$check($package.'/'.$name,32*1024**2,$sha);
                if (($file['bytes']??null)!==$bytes) throw new DomainException('calc_review_hash_changed');
                $entries[$name]=true;$total+=$bytes;
                if ($total>128*1024**2) throw new DomainException('calc_review_invalid');
            }
            if (array_diff(scandir($package)?:[],['.','..',...array_keys($entries)]))
                throw new DomainException('calc_review_invalid');
            if ($confirmedUpload) {
                $headers=array_values(array_filter($m['tables'],static fn(array $t):bool=>($t['table']??null)==='calculaties'));
                if(count($headers)!==1) throw new DomainException('calc_revision_header_scope_invalid');
                $file=fopen($package.'/'.$headers[0]['file'],'rb');
                if($file===false) throw new DomainException('calc_revision_header_unavailable');
                try {
                    $columns=fgetcsv($file,0,',','"','');
                    $row=fgetcsv($file,0,',','"','');
                    if(!is_array($columns)||!is_array($row)||count($columns)!==count($row)
                        ||count(array_unique($columns))!==count($columns)||fgetcsv($file,0,',','"','')!==false)
                        throw new DomainException('calc_revision_header_scope_invalid');
                    $fields=array_combine($columns,$row);
                    require_once __DIR__.'/../Calculation/OfficeCalcExternalRevisionPlan.php';
                    $embeddedRevision=\Brebo\Office\Calculation\OfficeCalcExternalRevisionPlan::embeddedDutchModified($fields['gewijzigd']??null,$fields['aangemaakt']??null);
                } finally {fclose($file);}
            }
            return $raw;
        });
    }

    /** Trusted authenticated confirmation service only. Retain the exact
     * confirmed wrapper, not just its hash. Never exposed as an HTTP response.
     */
    public function retainCalcConfirmation(string $owner,int $deal,int $revision,string $id,string $previewSha,string $reviewSha,string $raw):void
    {
        $this->owner($owner);
        if(getenv('OFFICE_BASE_PATH')!=='/office-test'||getenv('OFFICE_TEST_CALC_EXTERNAL_CONFIRM_ENABLED')!=='enabled'
            ||strlen($raw)>8000000||!preg_match('/^[a-f0-9]{64}$/D',$reviewSha)||!hash_equals($reviewSha,hash('sha256',$raw)))
            throw new DomainException('calc_confirmation_invalid');
        $this->inventoryLocked(function()use($owner,$deal,$revision,$id,$previewSha,$reviewSha,$raw):void {
            $job=$this->own($owner,$id);$r=$this->inventorySummary($job);
            if(($job['kind']??null)!=='calc_preview'||$job['deal_id']!==$deal||$job['deal_revision']!==$revision
                ||$r['state']!=='calc_preview_ready'||!hash_equals($r['review_sha256'],$previewSha))
                throw new DomainException('calc_review_scope_changed');
            $dir=$this->root.'/'.$id.'/calc-review';$this->privateDirectory($dir);
            $path=$dir.'/confirmation-'.$reviewSha.'.json';
            if(file_exists($path)||is_link($path)) {
                $this->privateFile($path);
                if(!hash_equals($reviewSha,(string)hash_file('sha256',$path)))throw new DomainException('calc_review_hash_changed');
                return;
            }
            // Bound abandoned confirmation evidence after rollback; never remove
            // or overwrite a confirmed source or the original upload.
            if(count(glob($dir.'/confirmation-*.json')?:[])>=8)throw new DomainException('calc_confirmation_capacity');
            $this->capacity($this->all(),strlen($raw));
            $tmp=tempnam($dir,'.confirm-');if($tmp===false)throw new RuntimeException('upload_storage_unavailable');
            try {
                if(!chmod($tmp,0600))throw new RuntimeException('upload_storage_unavailable');
                $f=fopen($tmp,'wb');if($f===false)throw new RuntimeException('upload_storage_unavailable');
                try {if(fwrite($f,$raw)!==strlen($raw)||!fflush($f)||!fsync($f))throw new RuntimeException('upload_storage_unavailable');}
                finally{fclose($f);}
                if(!chmod($tmp,0400)||!rename($tmp,$path))throw new RuntimeException('upload_storage_unavailable');
            } finally {if(is_file($tmp))@unlink($tmp);}
        });
    }

    /** Internal read of immutable evidence. Only the original upload owner and
     * exact DB-bound confirmation may be selected; never expose this via upload APIs. */
    public function readCalcConfirmation(string $owner,int $deal,string $reviewSha):?array
    {
        $this->owner($owner);
        if(getenv('OFFICE_BASE_PATH')!=='/office-test'||getenv('OFFICE_TEST_CALC_EXTERNAL_CONFIRM_ENABLED')!=='enabled'
            ||$deal<1||!preg_match('/^[a-f0-9]{64}$/D',$reviewSha)) throw new DomainException('calc_confirmation_invalid');
        return $this->inventoryLocked(function()use($owner,$deal,$reviewSha):?array {
            foreach($this->all() as $job){
                if(($job['kind']??null)!=='calc_preview'||$job['owner']!==$owner||$job['deal_id']!==$deal)continue;
                $dir=$this->root.'/'.$job['id'].'/calc-review';
                $path=$dir.'/confirmation-'.$reviewSha.'.json';
                if(!file_exists($path)&&!is_link($path))continue;
                $this->privateDirectory($dir);$this->privateFile($path);
                $raw=file_get_contents($path,false,null,0,8000001);
                if(!is_string($raw)||strlen($raw)>8000000||!hash_equals($reviewSha,hash('sha256',$raw)))
                    throw new DomainException('calc_review_hash_changed');
                $review=json_decode($raw,true,32,JSON_THROW_ON_ERROR);
                if(($review['upload_job_id']??null)!==$job['id']||($review['reviewed_by']??null)!==(int)$owner)
                    throw new DomainException('calc_review_scope_changed');
                return $review;
            }
            return null;
        });
    }

    /** Trusted CLI admission hint only. The worker must recheck pending state
     * under its own global lock. No browser route exposes this cross-owner scan.
     */
    public function nextPendingInventory(Closure $authorized): ?array
    {
        if (PHP_SAPI!=='cli') throw new DomainException('upload_worker_cli_required');
        return $this->locked(function()use($authorized) {
            $jobs=$this->all();
            usort($jobs,static fn(array $a,array $b):int=>($a['created_at']<=>$b['created_at'])?:strcmp($a['id'],$b['id']));
            foreach ($jobs as $job) {
                if ($job['state']!=='received_unverified'
                    || $this->inventorySummary($job)['state']!=='awaiting_inventory'
                    || $authorized($job['owner'])!==true) continue;
                $this->capacity($jobs,0);
                return ['owner'=>$job['owner'],'id'=>$job['id']];
            }
            return null;
        });
    }

    public function status(string $owner, string $id): array
    {
        $this->owner($owner);
        return $this->locked(fn() => $this->publicData($this->own($owner, $id), true));
    }

    /** Snapshot-bound, owner-scoped address evidence. Never take address text from POST. */
    private function addressRowsUnlocked(string $owner,string $id,string $manifest,bool $includeDossiers=false): array
    {
            $job=$this->own($owner,$id);
            $summary=$this->inventorySummary($job);
            if (!in_array($summary['state'],['inventory_ready','inventory_ready_with_errors'],true)
                || !hash_equals($summary['manifest_sha256'],$manifest) || !is_string($summary['address_index_sha256']??null))
                throw new DomainException('address_review_snapshot_changed');
            $path=$this->root.'/'.$id.'/address-proposals.json';
            $this->privateFile($path);
            if (filesize($path)>8*1024**2) throw new RuntimeException('address_review_index_invalid');
            $raw=file_get_contents($path,false,null,0,8*1024**2+1);
            if (!is_string($raw)||strlen($raw)>8*1024**2||!hash_equals($summary['address_index_sha256'],hash('sha256',$raw)))
                throw new DomainException('address_review_snapshot_changed');
            $data=json_decode($raw,true,16,JSON_THROW_ON_ERROR);
            $rows=$data['observations']??null;
            if (($data['contract']??null)!=='office-archive-address-proposals-v1'||($data['job_id']??null)!==$id
                ||($data['archive_sha256']??null)!==$summary['archive_sha256']||($data['manifest_sha256']??null)!==$manifest
                ||!is_array($rows)||!array_is_list($rows)||count($rows)>3000||count($rows)!==$summary['site_address_observations'])
                throw new RuntimeException('address_review_index_invalid');
            $seen=[];
            foreach ($rows as $row) {
                $loc=$row['locator']??null;
                if (!is_array($row)||!is_string($row['id']??null)||!preg_match('/^[a-f0-9]{64}$/D',$row['id'])
                    ||isset($seen[$row['id']])||!is_string($row['source_sha256']??null)||!preg_match('/^[a-f0-9]{64}$/D',$row['source_sha256'])
                    ||!is_string($row['source_member']??null)||strlen($row['source_member'])>4096
                    ||!is_string($row['value']??null)||strlen($row['value'])>960
                    ||!(($row['candidate_id']??null)===null||(is_string($row['candidate_id'])&&preg_match('/^[a-f0-9]{64}$/D',$row['candidate_id'])))
                    ||!(($row['candidate_name']??null)===null||(is_string($row['candidate_name'])&&strlen($row['candidate_name'])<=4096))
                    ||!is_array($loc)||!in_array($loc['kind']??null,['page','paragraph','text'],true)
                    ||!is_int($loc['number']??null)||$loc['number']<1||$loc['number']>10000
                    ||!is_int($loc['line']??null)||$loc['line']<1||$loc['line']>1000000)
                    throw new RuntimeException('address_review_index_invalid');
                $seen[$row['id']]=true;
            }
            return $includeDossiers?['rows'=>$rows,'dossiers'=>$data['dossiers']??[]]:$rows;
    }

    /** Source-bound, limited folder summary; never a document access grant. */
    private function dossierSummary(array $snapshot,array $evidence): ?array
    {
        $id=$evidence['candidate_id']??null;
        if ($id===null) return null;
        $dossiers=$snapshot['dossiers'];
        if (!is_array($dossiers)||count($dossiers)>3000) throw new RuntimeException('archive_dossier_index_invalid');
        $d=$dossiers[$id]??null;
        // An older inventory may be used for building review but requires
        // a fresh inventory pass before project association.
        if ($d===null) return null;
        if (!is_array($d)||($d['candidate_id']??null)!==$id
            ||!is_string($d['source_folder']??null)||strlen($d['source_folder'])>4096
            ||!is_string($d['suggested_name']??null)||strlen($d['suggested_name'])>4096
            ||!is_int($d['file_count']??null)||$d['file_count']<1||$d['file_count']>20000
            ||!is_bool($d['nested_candidate']??null)
            ||!is_array($d['role_counts']??null)||count($d['role_counts'])>32)
            throw new RuntimeException('archive_dossier_index_invalid');
        $total=0;
        foreach ($d['role_counts'] as $role=>$count) {
            if (!is_string($role)||!preg_match('/^[a-z_]{1,48}$/D',$role)
                ||!is_int($count)||$count<1||$count>$d['file_count'])
                throw new RuntimeException('archive_dossier_index_invalid');
            $total+=$count;
        }
        if ($total!==$d['file_count']||$d['suggested_name']!==$evidence['candidate_name'])
            throw new RuntimeException('archive_dossier_index_invalid');
        return $d;
    }

    private function addressRows(string $owner,string $id,string $manifest): array
    {
        $this->owner($owner);
        return $this->locked(fn()=>$this->addressRowsUnlocked($owner,$id,$manifest));
    }

    /** Serialize decision publication with the offline worker; order is worker lock then upload lock. */
    private function inventoryLocked(Closure $operation): mixed
    {
        $path=$this->root.'/.inventory-worker.lock';
        $this->privateFile($path);
        $lock=fopen($path,'r+b');
        if ($lock===false) throw new RuntimeException('address_review_lock_unavailable');
        try {
            if (!flock($lock,LOCK_EX|LOCK_NB)) throw new DomainException('address_review_inventory_busy');
            return $this->locked($operation);
        } finally {flock($lock,LOCK_UN);fclose($lock);}
    }

    private static function decisionHash(array $record): string
    {
        return hash('sha256',json_encode($record,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_PRESERVE_ZERO_FRACTION));
    }

    /** Private append-only decision history, never a second building register. */
    private function readDecisions(string $owner,string $id): array
    {
        $path=$this->root.'/'.$id.'/address-decisions.json';
        clearstatcache(true,$path);
        if (!file_exists($path)&&!is_link($path)) return ['records'=>[],'latest'=>[]];
        $this->privateFile($path);
        $raw=file_get_contents($path,false,null,0,self::DECISION_LIMIT+1);
        if (!is_string($raw)||strlen($raw)>self::DECISION_LIMIT) throw new RuntimeException('address_decisions_invalid');
        $data=json_decode($raw,true,20,JSON_THROW_ON_ERROR);
        $records=$data['records']??null;
        if (($data['contract']??null)!=='office-archive-address-decisions-v1'||($data['job_id']??null)!==$id
            ||($data['owner']??null)!==$owner||!is_array($records)||!array_is_list($records)||count($records)>self::MAX_DECISIONS)
            throw new RuntimeException('address_decisions_invalid');
        $latest=[];
        foreach ($records as $record) {
            if (!is_array($record)||($record['owner']??null)!==$owner||($record['job_id']??null)!==$id
                ||!is_int($record['revision']??null)||!is_int($record['recorded_at']??null)
                ||($record['canonical_records_created']??null)!==false
                ||($record['import_authorized']??null)!==false
                ||!is_array($record['decision']??null)
                ||!in_array($record['decision']['choice']??null,['existing_candidate','new_candidate','manual_review','not_project_address'],true))
                throw new RuntimeException('address_decisions_invalid');
            foreach (['proposal_id','manifest_sha256','source_sha256','evidence_sha256','record_hash'] as $key)
                if (!is_string($record[$key]??null)||!preg_match('/^[a-f0-9]{64}$/D',$record[$key]))
                    throw new RuntimeException('address_decisions_invalid');
            $hash=$record['record_hash'];
            unset($record['record_hash']);
            $key=$record['manifest_sha256'].':'.$record['proposal_id'];
            $previous=$latest[$key]??null;
            if (!hash_equals(self::decisionHash($record),$hash)
                ||$record['revision']!==($previous['revision']??0)+1
                ||($record['previous_hash']??null)!==($previous['record_hash']??null))
                throw new RuntimeException('address_decisions_invalid');
            $record['record_hash']=$hash;
            $latest[$key]=$record;
        }
        return ['records'=>$records,'latest'=>$latest];
    }

    private static function decisionSummary(?array $record): ?array
    {
        if ($record===null) return null;
        // Never leak previously matched building IDs, names or private register
        // details from saved decisions after access may have been revoked.
        return ['revision'=>$record['revision'],'choice'=>$record['decision']['choice'],
            'reason'=>$record['decision']['reason'],'recorded_at'=>$record['recorded_at'],
            'record_hash'=>$record['record_hash'],'import_authorized'=>false];
    }

    private function writeDecisions(string $owner,string $id,array $records): void
    {
        $bytes=json_encode(['contract'=>'office-archive-address-decisions-v1','job_id'=>$id,'owner'=>$owner,
            'records'=>$records],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_PRESERVE_ZERO_FRACTION);
        if (count($records)>self::MAX_DECISIONS||strlen($bytes)>self::DECISION_LIMIT)
            throw new DomainException('address_decision_history_limit');
        $this->capacity($this->all(),strlen($bytes)+4096);
        $dir=$this->root.'/'.$id;
        $tmp=tempnam($dir,'.decision-');
        if ($tmp===false) throw new RuntimeException('address_decision_storage_unavailable');
        try {
            if (!chmod($tmp,0600)) throw new RuntimeException('address_decision_storage_unavailable');
            $handle=fopen($tmp,'wb');
            if ($handle===false) throw new RuntimeException('address_decision_storage_unavailable');
            try {
                if (fwrite($handle,$bytes)!==strlen($bytes)||!fflush($handle)||!fsync($handle))
                    throw new RuntimeException('address_decision_storage_unavailable');
            } finally {fclose($handle);}
            if (!rename($tmp,$dir.'/address-decisions.json')) throw new RuntimeException('address_decision_storage_unavailable');
        } finally {if (is_file($tmp)) @unlink($tmp);}
    }

    /** The caller supplies only a server-built, freshly checked decision, not a browser payload. */
    public function saveAddressDecision(string $owner,string $id,string $manifest,array $evidence,int $expectedRevision,array $decision): array
    {
        $this->owner($owner);
        if ($expectedRevision<0||$expectedRevision>=self::MAX_DECISIONS) throw new DomainException('address_decision_revision_invalid');
        return $this->inventoryLocked(function() use($owner,$id,$manifest,$evidence,$expectedRevision,$decision) {
            $found=null;
            foreach ($this->addressRowsUnlocked($owner,$id,$manifest) as $row)
                if ($row['id']===($evidence['id']??null)) {$found=$row;break;}
            if ($found===null||$found!==$evidence) throw new DomainException('address_review_snapshot_changed');
            $ledger=$this->readDecisions($owner,$id);
            $previous=$ledger['latest'][$manifest.':'.$found['id']]??null;
            $revision=$previous['revision']??0;
            if ($previous!==null&&$revision===$expectedRevision+1
                &&$previous['decision']===$decision
                &&$previous['evidence_sha256']===self::decisionHash($found))
                return self::decisionSummary($previous);
            if ($revision!==$expectedRevision) throw new DomainException('address_decision_revision_conflict');
            $record=['owner'=>$owner,'job_id'=>$id,'manifest_sha256'=>$manifest,'proposal_id'=>$found['id'],
                'source_sha256'=>$found['source_sha256'],'evidence_sha256'=>self::decisionHash($found),
                'candidate_id'=>$found['candidate_id']??null,'revision'=>$revision+1,
                'previous_hash'=>$previous['record_hash']??null,'recorded_at'=>time(),'decision'=>$decision,
                'import_authorized'=>false,'canonical_records_created'=>false];
            $record['record_hash']=self::decisionHash($record);
            $ledger['records'][]=$record;
            $this->writeDecisions($owner,$id,$ledger['records']);
            return self::decisionSummary($record);
        });
    }

    /** Apply only the current saved decision against the exact worker source.
     * The trusted callback owns its database transaction. A DB audit receipt,
     * not a second file write, must make canonical execution retry-safe.
     */
    public function withAddressDecision(string $owner,string $id,string $manifest,string $proposal,
        int $revision,string $recordHash,Closure $apply,bool $includeDocuments=false,?string $documentId=null): mixed
    {
        $this->owner($owner);
        return $this->inventoryLocked(function() use($owner,$id,$manifest,$proposal,$revision,$recordHash,$apply,$includeDocuments,$documentId) {
            $found=null;
            $snapshot=$this->addressRowsUnlocked($owner,$id,$manifest,true);
            foreach ($snapshot['rows'] as $row)
                if ($row['id']===$proposal) {$found=$row;break;}
            $ledger=$this->readDecisions($owner,$id);
            $record=$ledger['latest'][$manifest.':'.$proposal]??null;
            if ($found===null||$record===null||$record['revision']!==$revision
                ||!hash_equals($record['record_hash'],$recordHash)
                ||!hash_equals($record['evidence_sha256'],self::decisionHash($found)))
                throw new DomainException('address_apply_decision_changed');
            $summary=$this->inventorySummary($this->own($owner,$id));
            if (!in_array($summary['state'],['inventory_ready','inventory_ready_with_errors'],true)
                ||!hash_equals($summary['manifest_sha256'],$manifest))
                throw new DomainException('address_review_snapshot_changed');
            $context=['archive_sha256'=>$summary['archive_sha256'],'evidence'=>$found,'record'=>$record,
                'dossier'=>$this->dossierSummary($snapshot,$found)];
            if ($includeDocuments) {
                $context['documents']=$this->preparedDocuments($id,$summary,$found['candidate_id']??null);
                if ($documentId!==null) {
                    $selected=null;
                    foreach ($context['documents'] as $doc) if ($doc['id']===$documentId) {$selected=$doc;break;}
                    if ($selected===null) throw new DomainException('archive_document_not_prepared');
                    $dir=$this->root.'/'.$id.'/document-stage';
                    $this->privateDirectory($dir);
                    $path=$dir.'/'.$selected['sha256'];
                    $this->privateFile($path);
                    if (filesize($path)!==$selected['bytes']||!hash_equals($selected['sha256'],(string)hash_file('sha256',$path)))
                        throw new DomainException('archive_document_source_changed');
                    $this->capacity($this->all(),$selected['bytes']);
                    $context['document']=$selected+['path'=>$path];
                }
            } elseif ($documentId!==null) throw new DomainException('archive_document_not_prepared');
            return $apply($context);
        });
    }

    private function preparedDocuments(string $id,array $summary,?string $candidate): array
    {
        if ($candidate===null||!is_string($summary['document_index_sha256']??null))
            throw new DomainException('archive_document_inventory_required');
        $path=$this->root.'/'.$id.'/project-documents.json';
        $this->privateFile($path);
        $raw=file_get_contents($path,false,null,0,1024**2+1);
        if (!is_string($raw)||strlen($raw)>1024**2||!hash_equals($summary['document_index_sha256'],hash('sha256',$raw)))
            throw new DomainException('archive_document_source_changed');
        $data=json_decode($raw,true,16,JSON_THROW_ON_ERROR);
        $docs=$data['documents']??null;
        if (($data['contract']??null)!=='office-archive-project-documents-v1'||($data['job_id']??null)!==$id
            ||($data['archive_sha256']??null)!==$summary['archive_sha256']||($data['manifest_sha256']??null)!==$summary['manifest_sha256']
            ||!is_array($docs)||!array_is_list($docs)||count($docs)!==$summary['prepared_documents'])
            throw new RuntimeException('archive_document_index_invalid');
        $result=[];$seen=[];
        foreach ($docs as $doc) {
            if (!is_array($doc)) throw new RuntimeException('archive_document_index_invalid');
            foreach (['id','sha256','candidate_id'] as $key)
                if (!is_string($doc[$key]??null)||!preg_match('/^[a-f0-9]{64}$/D',$doc[$key]))
                    throw new RuntimeException('archive_document_index_invalid');
            if (isset($seen[$doc['id']])||!is_string($doc['source_member']??null)||strlen($doc['source_member'])>4096
                ||!is_string($doc['filename']??null)||strlen($doc['filename'])>255||$doc['filename']!==basename($doc['source_member'])
                ||!is_int($doc['bytes']??null)||$doc['bytes']<1||$doc['bytes']>25*1024**2
                ||!is_string($doc['suggested_role']??null)||!preg_match('/^[a-z_]{1,48}$/D',$doc['suggested_role'])
                ||!hash_equals(hash('sha256',$summary['archive_sha256']."\0".$doc['source_member']),$doc['id']))
                throw new RuntimeException('archive_document_index_invalid');
            $seen[$doc['id']]=true;
            if ($doc['candidate_id']===$candidate) $result[]=$doc;
        }
        return $result;
    }

    public function addressProposals(string $owner,string $id,string $manifest,int $offset): array
    {
        if ($offset<0||$offset>3000) throw new DomainException('address_review_offset_invalid');
        $this->owner($owner);
        return $this->locked(function() use($owner,$id,$manifest,$offset) {
            $rows=$this->addressRowsUnlocked($owner,$id,$manifest);
            $ledger=$this->readDecisions($owner,$id);
            $counts=['unreviewed'=>0,'existing_candidate'=>0,'new_candidate'=>0,'manual_review'=>0,'not_project_address'=>0];
            $page=[];
            foreach ($rows as $i=>$row) {
                $record=$ledger['latest'][$manifest.':'.$row['id']]??null;
                if ($record!==null&&$record['evidence_sha256']!==self::decisionHash($row))
                    throw new DomainException('address_review_snapshot_changed');
                $counts[$record['decision']['choice']??'unreviewed']++;
                if ($i>=$offset&&$i<$offset+25) $page[]=$row+['decision'=>self::decisionSummary($record)];
            }
            return ['total'=>count($rows),'offset'=>$offset,'rows'=>$page,'decision_counts'=>$counts];
        });
    }

    public function addressProposal(string $owner,string $id,string $manifest,string $proposal): array
    {
        foreach ($this->addressRows($owner,$id,$manifest) as $row)
            if (hash_equals($row['id'],$proposal)) return $row;
        throw new DomainException('address_review_proposal_not_found');
    }

    public function begin(string $owner, string $name, int $size): array
    {
        $this->owner($owner);
        if (!$this->validName($name) || $size < 1 || $size > self::MAX_BYTES)
            throw new DomainException('upload_invalid_archive');
        return $this->beginSource($owner,$name,$size,[]);
    }

    /** Test pilot only. Same owner quota, upload lock and immutable received bytes. */
    public function beginCalcPreview(string $owner, string $name, int $size, int $dealId, int $revision): array
    {
        $this->owner($owner);
        $scope=['kind'=>'calc_preview','deal_id'=>$dealId,'deal_revision'=>$revision];
        if (!$this->validSource(['name'=>$name,'size'=>$size]+$scope)) throw new DomainException('upload_invalid_calc');
        return $this->beginSource($owner,$name,$size,$scope);
    }

    private function beginSource(string $owner, string $name, int $size, array $scope): array
    {
        return $this->locked(function () use ($owner, $name, $size, $scope) {
            $jobs = $this->all();
            $reserved = $size + self::INVENTORY_JOB_RESERVE;
            $open = 0;
            foreach ($jobs as $job) if ($job['owner'] === $owner) {
                $reserved += $job['size'] + self::INVENTORY_JOB_RESERVE;
                if ($job['state'] === 'receiving') ++$open;
            }
            if ($reserved > self::SCOPE_BYTES || $open >= self::MAX_OPEN_PER_OWNER || count($jobs) >= self::MAX_JOBS)
                throw new DomainException('upload_quota');
            $this->capacity($jobs, $size);
            $id = bin2hex(random_bytes(16));
            $dir = $this->root.'/'.$id;
            if (!mkdir($dir, 0700)) throw new RuntimeException('upload_storage_unavailable');
            try {
                $f = fopen($dir.'/archive.bin', 'x+b');
                if ($f === false) throw new RuntimeException('upload_storage_unavailable');
                fclose($f);
                if (!chmod($dir.'/archive.bin', 0600)) throw new RuntimeException('upload_storage_unavailable');
                $job = ['id'=>$id, 'owner'=>$owner, 'name'=>$name, 'size'=>$size, 'offset'=>0,
                    'hashes'=>[], 'state'=>'receiving', 'created_at'=>time()]+$scope;
                $this->persist($job);
                return $this->publicData($job, true);
            } catch (\Throwable $e) {
                @unlink($dir.'/archive.bin'); @unlink($dir.'/upload.json'); @rmdir($dir);
                throw $e;
            }
        });
    }

    public function chunk(string $owner, string $id, int $offset, string $bytes, string $hash): array
    {
        $this->owner($owner);
        $length = strlen($bytes);
        if ($offset < 0 || $offset % self::CHUNK_BYTES !== 0 || $length < 1 || $length > self::CHUNK_BYTES
            || !preg_match('/^[a-f0-9]{64}$/D', $hash) || !hash_equals(hash('sha256', $bytes), $hash))
            throw new DomainException('upload_invalid_chunk');
        return $this->locked(function () use ($owner, $id, $offset, $bytes, $hash, $length) {
            $job = $this->own($owner, $id);
            if ($offset >= $job['size'] || $length !== min(self::CHUNK_BYTES, $job['size'] - $offset))
                throw new DomainException('upload_invalid_chunk');
            if ($offset < $job['offset']) {
                // Idempotent retry of an already committed range, never overwrite.
                if (!hash_equals($job['hashes'][intdiv($offset, self::CHUNK_BYTES)] ?? '', $hash))
                    throw new DomainException('upload_chunk_conflict');
                return $this->publicData($job);
            }
            if ($job['state'] !== 'receiving' || $offset !== $job['offset'])
                throw new DomainException('upload_offset_conflict');
            $this->capacity($this->all(), 0);
            $f = fopen($this->root.'/'.$id.'/archive.bin', 'r+b');
            if ($f === false) throw new RuntimeException('upload_storage_unavailable');
            try {
                if (!ftruncate($f, $offset) || fseek($f, $offset) !== 0
                    || fwrite($f, $bytes) !== $length || !fflush($f) || !fsync($f))
                    throw new RuntimeException('upload_storage_unavailable');
                $job['hashes'][] = $hash;
                $job['offset'] += $length;
                if ($job['offset'] === $job['size']) $job['state'] = 'received_unverified';
                $this->persist($job);
            } finally { fclose($f); }
            return $this->publicData($job);
        });
    }

    public function cancel(string $owner, string $id): void
    {
        $this->owner($owner);
        $this->locked(function () use ($owner, $id) {
            $job = $this->own($owner, $id);
            if ($job['state'] !== 'receiving') throw new DomainException('upload_already_received');
            $dir = $this->root.'/'.$id;
            // Do not remove received originals or other workers' artifacts.
            $names = array_values(array_diff(scandir($dir) ?: [], ['.','..']));
            sort($names);
            if ($names !== ['archive.bin','upload.json']) throw new RuntimeException('upload_storage_corrupt');
            if (!unlink($dir.'/archive.bin') || !unlink($dir.'/upload.json') || !rmdir($dir))
                throw new RuntimeException('upload_storage_unavailable');
        });
    }
}
