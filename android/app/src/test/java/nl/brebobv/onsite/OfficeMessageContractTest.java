package nl.brebobv.onsite;

import org.json.*;
import org.junit.Test;
import java.util.Collections;
import static org.junit.Assert.*;

public class OfficeMessageContractTest {
    private static final String ID="00000000-0000-4000-8000-000000000001";
    private JSONObject message() throws Exception {
        JSONObject doc=new JSONObject().put("id","12").put("title","Tekening").put("mime_type","application/pdf").put("byte_size",1024);
        return new JSONObject().put("message_id",ID).put("project_id","10").put("project_title","Fixture")
            .put("sender","Projectleiding").put("reply_event_id",JSONObject.NULL).put("body","OK")
            .put("sent_at","2026-12-14 08:00:00").put("received_at",JSONObject.NULL).put("read_at",JSONObject.NULL)
            .put("documents",new JSONArray().put(doc));
    }
    private JSONObject envelope(JSONObject message)throws Exception{
        return new JSONObject().put("ok",true).put("contract",OfficeMessageContract.NAME).put("messages",new JSONArray().put(message));
    }
    @Test public void validPersonalMessageAndReceipt()throws Exception{
        assertEquals(1,OfficeMessageContract.list(envelope(message())).length());
        JSONObject receipt=OfficeMessageContract.receipt(Collections.singletonList(ID),"received").put("ok",true);
        OfficeMessageContract.validateReceipt(receipt,Collections.singletonList(ID),"received");
        try{OfficeMessageContract.validateReceipt(receipt,Collections.singletonList(ID),"read");fail("Wrong receipt action");}catch(JSONException expected){}
    }
    @Test public void photoAlbumContainsOnlySupportedImageTypes()throws Exception{
        JSONObject doc=message().getJSONArray("documents").getJSONObject(0);
        assertFalse(OfficeMessageContract.isPhoto(doc));
        for(String mime:new String[]{"image/jpeg","image/png"}){
            doc.put("mime_type",mime);
            assertTrue(OfficeMessageContract.document(doc));
            assertTrue(OfficeMessageContract.isPhoto(doc));
        }
        doc.put("mime_type","audio/wav");
        assertFalse(OfficeMessageContract.isPhoto(doc));
        doc.put("mime_type","image/svg+xml");
        assertFalse(OfficeMessageContract.isPhoto(doc));
        assertFalse(OfficeMessageContract.document(doc));
    }
    @Test public void invalidReadStatusAndAttachmentRejected()throws Exception{
        try{OfficeMessageContract.list(envelope(message().put("read_at","2026-12-14 08:01:00")));fail("Read without receipt");}catch(JSONException expected){}
        JSONObject bad=message();
        bad.getJSONArray("documents").getJSONObject(0).put("mime_type","text/html");
        try{OfficeMessageContract.list(envelope(bad));fail("Invalid attachment");}catch(JSONException expected){}
    }
}
