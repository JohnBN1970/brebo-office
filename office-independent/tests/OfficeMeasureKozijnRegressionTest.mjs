import assert from 'node:assert/strict';

import {
    MeasurePhotoQueue
} from '../public/assets/office-measure-kozijn-camera.mjs';

import {
    MeasurePhotoSync
} from '../public/assets/office-measure-kozijn-photo-sync.mjs';

import {
    prepareOfflineRecord,
    recoveryDecision
} from '../public/assets/office-measure-kozijn-offline.mjs';

import {
    validateBootstrap
} from '../public/assets/office-measure-kozijn-start.mjs';

let count=0;

function pass(label) {
    count++;
    console.log('PASS:',label);
}

const form={
    algemeen:{klant:'BREBO'},
    logistiek:{situatieschets:'[]'},
    kozijnen:[{
        positie:'K01',
        buiten_breedte_mm:'1250'
    }],
    ondertekening:{handtekening:'[]'}
};

const queue=new MeasurePhotoQueue();

const photo=new File(
    [new Uint8Array([255,216,255,217])],
    'test.jpg',
    {type:'image/jpeg'}
);

queue.add('K01','buitenzijde',photo);
queue.add('K01','binnenzijde',photo);

assert.equal(queue.count(),2);
pass('Multiple evidence photos');

let revision=4;
let calls=0;
let checkpoints=0;

const sync={
    snapshot:()=>({
        buildingId:5,
        opnameId:23,
        revision,
        form,
        writable:true,
        dirty:false,
        conflict:false
    }),

    async load() {
        return this.snapshot();
    }
};

const uploader=new MeasurePhotoSync({
    sync,
    queue,

    checkpoint:async()=>{
        checkpoints++;
    },

    getUploadContext:async state=>({
        revision:state.revision,
        csrf:'test-fixture'
    }),

    transport:async(url,options)=>{
        calls++;

        assert.equal(
            Number(options.body.get('revision')),
            revision
        );

        revision++;

        return {
            ok:true,
            json:async()=>({
                ok:true,
                document_id:100+calls,
                revision
            })
        };
    }
});

const result=await uploader.flush();

assert.equal(result.uploaded,2);
pass('Sequential photo registration');

assert.equal(revision,6);
pass('Revision synchronized');

assert.equal(queue.count(),0);
pass('Confirmed photos removed');

assert.ok(checkpoints>=4);
pass('Upload checkpoints executed');

await uploader.flush();

assert.equal(calls,2);
pass('Confirmed photos not resent');

queue.add('K01','detail_onderhoek',photo);

queue.items[0].status='uncertain';

await assert.rejects(
    ()=>uploader.flush(),
    /PHOTO_REGISTRATION_UNCERTAIN/
);
pass('Uncertain upload not retried');

const local=prepareOfflineRecord({
    operatorId:7,
    buildingId:5,
    opnameId:23,
    revision,
    form,
    dirty:true,
    photos:queue.items,
    csrf:'NOT_FOR_STORAGE'
});

assert.equal(
    Object.hasOwn(local,'csrf'),false
);
pass('Session token not stored');

assert.equal(
    local.photos[0].status,'uncertain'
);
pass('Uncertain status persisted');

assert.equal(
    recoveryDecision(local,{
        buildingId:5,
        opnameId:23,
        revision
    }),
    'RESTORE_LOCAL_DRAFT'
);
pass('Matching revision recoverable');

assert.equal(
    recoveryDecision(local,{
        buildingId:5,
        opnameId:23,
        revision:revision+1
    }),
    'MANUAL_CONFLICT_REVIEW'
);
pass('Concurrent revision protected');

assert.throws(
    ()=>validateBootstrap({
        contract_version:'1.0',
        building_id:5,
        opname_id:23,
        operator_id:0
    },{
        buildingId:5,
        opnameId:23
    }),
    /INVALID_BOOTSTRAP/
);
pass('Invalid operator rejected');

console.log(`MOBILE_REGRESSION_TESTS=${count}/${count}`);
