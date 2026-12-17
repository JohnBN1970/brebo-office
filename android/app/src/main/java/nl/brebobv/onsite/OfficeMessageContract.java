package nl.brebobv.onsite;

import org.json.*;
import java.util.*;
import java.nio.charset.StandardCharsets;

final class OfficeMessageContract {
    static final String NAME="onsite-office-messages-v1";
    static boolean messageId(String id){
        return id!=null&&id.matches("[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}");
    }
    static boolean numberId(String id){return id!=null&&id.matches("[1-9][0-9]{0,18}");}
    static boolean isPhoto(JSONObject doc){
        return "image/jpeg".equals(doc.optString("mime_type"))||"image/png".equals(doc.optString("mime_type"));
    }
    static boolean document(JSONObject doc)throws JSONException{
        String mime=doc.getString("mime_type");
        long size=doc.getLong("byte_size");
        return numberId(doc.getString("id"))&&size>0&&size<=25*1024*1024&&
            (mime.equals("application/pdf")||mime.equals("image/jpeg")||mime.equals("image/png")
             ||(mime.equals("audio/wav")&&size<=960044));
    }
    static JSONArray list(JSONObject response)throws JSONException{
        if(!response.getBoolean("ok")||!NAME.equals(response.getString("contract")))throw new JSONException("Invalid mailbox");
        JSONArray messages=response.getJSONArray("messages");
        if(messages.length()>100)throw new JSONException("Mailbox limit");
        Set<String> ids=new HashSet<>();
        for(int i=0;i<messages.length();i++){
            JSONObject m=messages.getJSONObject(i);
            String id=m.getString("message_id");
            if(!messageId(id)||!ids.add(id)||!numberId(m.getString("project_id"))
                ||(!m.isNull("reply_event_id")&&!messageId(m.getString("reply_event_id")))
                ||m.getString("body").getBytes(StandardCharsets.UTF_8).length>4000
                ||(!m.isNull("read_at")&&m.isNull("received_at")))throw new JSONException("Invalid message");
            m.getString("project_title");m.getString("sender");m.getString("sent_at");
            JSONArray docs=m.getJSONArray("documents");
            Set<String> docIds=new HashSet<>();
            if(docs.length()>5)throw new JSONException("Attachment limit");
            for(int j=0;j<docs.length();j++){
                JSONObject d=docs.getJSONObject(j);d.getString("title");
                if(!document(d)||!docIds.add(d.getString("id")))throw new JSONException("Invalid attachment");
            }
        }
        return messages;
    }
    static JSONObject receipt(List<String> ids,String action)throws JSONException{
        if(ids.isEmpty()||ids.size()>100||new HashSet<>(ids).size()!=ids.size()
            ||(!action.equals("received")&&!action.equals("read")))throw new JSONException("Invalid receipt");
        for(String id:ids)if(!messageId(id))throw new JSONException("Invalid message ID");
        return new JSONObject().put("contract",NAME).put("action",action).put("message_ids",new JSONArray(ids));
    }
    static void validateReceipt(JSONObject result,List<String> ids,String action)throws JSONException{
        if(!result.getBoolean("ok")||!NAME.equals(result.getString("contract"))||!action.equals(result.getString("action")))
            throw new JSONException("Invalid receipt");
        JSONArray returned=result.getJSONArray("message_ids");Set<String> actual=new HashSet<>();
        for(int i=0;i<returned.length();i++)actual.add(returned.getString(i));
        if(returned.length()!=ids.size()||!actual.equals(new HashSet<>(ids)))throw new JSONException("Receipt mismatch");
    }
}
