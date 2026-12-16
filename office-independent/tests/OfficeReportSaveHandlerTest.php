<?php
declare(strict_types=1);
use Brebo\Office\Documents\{OfficeReportContextGate,OfficeReportDraftStore,OfficeReportDraftService,OfficeReportSaveHandler};
foreach (['OfficeReportContextGate','OfficeReportDraftStore','OfficeReportDraftService','OfficeReportSaveHandler'] as $name) require_once __DIR__.'/../src/Documents/'.$name.'.php';
$store = new class implements OfficeReportDraftStore {
    private array $rows=[];
    public function read(string $type,string $id,string $report): ?array {
        return $this->rows[$type.'/'.$id.'/'.$report] ?? null;
    }
    public function append(string $type,string $id,string $report,int $expected,string $actor,array $draft): int {
        if ($type==='deal') throw new RuntimeException('report_deal_locked');
        if (($this->read($type,$id,$report)['revision']??0)!==$expected) throw new RuntimeException('report_revision_conflict');
        $this->rows[$type.'/'.$id.'/'.$report]=['revision'=>$expected+1,'actor_id'=>$actor,'draft'=>$draft];
        return $expected+1;
    }
};
$service=new OfficeReportDraftService(new OfficeReportContextGate(static fn($actor,$type,$id,$action)=>$actor==='7'&&$type==='project'&&$id==='12'),$store);
$handler=new OfficeReportSaveHandler($service,static fn($actor,$token)=>$token==='valid');
$draft=['schema_version'=>1,'status'=>'draft','chapters'=>[]];
$body=static fn($revision)=>json_encode(['expected_revision'=>$revision,'draft'=>$draft],JSON_THROW_ON_ERROR);
$check=static function($actual,$expected){if($actual!==$expected)throw new RuntimeException('Unexpected result: '.json_encode($actual));};
$check($handler->handle('7','project','12','r1','invalid',$body(0))[0],403);
$check($handler->handle('8','project','12','r1','valid',$body(0))[0],403);
$check($handler->handle('7','project','13','r1','valid',$body(0))[0],403);
$check($handler->handle('7','deal','12','r1','valid',$body(0))[0],403);
$check($handler->handle('7','project','12','r1','valid','{')[0],400);
$check($handler->handle('7','project','12','r1','valid',$body(0)),[200,['revision'=>1]]);
$check($handler->handle('7','project','12','r1','valid',$body(0))[0],409);
$check($handler->handle('7','project','12','r1','valid',$body(1)),[200,['revision'=>2]]);
$check($service->read('7','project','12','r1')['revision'],2);
$check($handler->handle('7','project','12','r2','valid',$body(0)),[200,['revision'=>1]]);

$dealService = new OfficeReportDraftService(
    new OfficeReportContextGate(
        static fn($actor,$type,$id,$action) =>
            $actor==='7' && $type==='deal' && $id==='12'
    ), $store
);
$dealHandler = new OfficeReportSaveHandler(
    $dealService, static fn($actor,$token)=>$token==='valid'
);
$check(
    $dealHandler->handle('7','deal','12','r1','valid',$body(0)),
    [409,['error'=>'report_deal_locked']]
);
echo "LOCKED_DEAL_HTTP_409 PASS\\n";
echo "Report autosave regression passed\n";
