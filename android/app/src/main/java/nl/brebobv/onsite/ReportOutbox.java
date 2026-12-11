package nl.brebobv.onsite;

import android.content.Context;
import android.util.AtomicFile;
import org.json.*;
import javax.crypto.Cipher;
import javax.crypto.spec.GCMParameterSpec;
import javax.crypto.spec.SecretKeySpec;
import java.io.*;
import java.nio.charset.StandardCharsets;
import java.security.MessageDigest;
import java.util.UUID;

/** One explicitly submitted, immutable, encrypted report per device. No plaintext on disk. */
final class ReportOutbox {
    static final int LIMIT=4_300_000;
    static final String CONTRACT="onsite-project-report-v1";
    record Pending(JSONObject payload,int blockedStatus){}
    enum Outcome { EMPTY, RECEIVED, RETRY, BLOCKED }
    private static File file(Context context){return new File(context.getNoBackupFilesDir(),"onsite-report.sealed");}
    private static SecretKeySpec key(String token)throws Exception{
        return new SecretKeySpec(MessageDigest.getInstance("SHA-256").digest(("OnSite report outbox v1:"+token).getBytes(StandardCharsets.UTF_8)),"AES");
    }
    static String event(JSONObject payload)throws Exception{
        if(!CONTRACT.equals(payload.getString("contract")))throw new JSONException("Invalid report contract");
        String event=payload.getString("event_id");
        if(!event.matches("[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}"))throw new JSONException("Invalid event ID");
        return event;
    }
    static synchronized Pending read(Context context,String token)throws Exception{
        AtomicFile atomic=new AtomicFile(file(context));
        byte[] bytes;
        try(FileInputStream in=atomic.openRead()){
            if(in.getChannel().size()>4_400_000)throw new IOException("Report too large");
            ByteArrayOutputStream data=new ByteArrayOutputStream();byte[] part=new byte[8192];int n;
            while((n=in.read(part))!=-1){if(data.size()>4_400_000-n)throw new IOException("Report too large");data.write(part,0,n);}
            bytes=data.toByteArray();
        }catch(FileNotFoundException absent){if(!file(context).exists())return null;throw absent;}
        if(bytes.length<28)throw new IOException("Invalid encrypted report");
        Cipher cipher=Cipher.getInstance("AES/GCM/NoPadding");
        cipher.init(Cipher.DECRYPT_MODE,key(token),new GCMParameterSpec(128,bytes,0,12));
        JSONObject wrapper=new JSONObject(new String(cipher.doFinal(bytes,12,bytes.length-12),StandardCharsets.UTF_8));
        JSONObject payload=wrapper.getJSONObject("payload");event(payload);
        if(payload.toString().getBytes(StandardCharsets.UTF_8).length>LIMIT)throw new IOException("Report too large");
        return new Pending(payload,wrapper.getInt("blocked_status"));
    }
    private static void write(Context context,String token,Pending pending)throws Exception{
        byte[] plain=new JSONObject().put("payload",pending.payload()).put("blocked_status",pending.blockedStatus()).toString().getBytes(StandardCharsets.UTF_8);
        Cipher cipher=Cipher.getInstance("AES/GCM/NoPadding");cipher.init(Cipher.ENCRYPT_MODE,key(token));
        if(cipher.getIV().length!=12)throw new IOException("Unexpected IV");
        byte[] encrypted=cipher.doFinal(plain);
        AtomicFile atomic=new AtomicFile(file(context));FileOutputStream stream=atomic.startWrite();
        try{stream.write(cipher.getIV());stream.write(encrypted);atomic.finishWrite(stream);}
        catch(Exception e){atomic.failWrite(stream);throw e;}
    }
    static synchronized void enqueue(Context context,String token,JSONObject payload)throws Exception{
        if(payload.toString().getBytes(StandardCharsets.UTF_8).length>LIMIT)throw new IOException("Report too large");
        event(payload);
        if(read(context,token)!=null)throw new IOException("A report is already pending");
        write(context,token,new Pending(payload,0));
    }
    static synchronized void clear(Context context){new AtomicFile(file(context)).delete();}
    static Outcome flush(Context context,String token,boolean manual)throws Exception{
        // Callers hold the existing worker lock, also used during device unlink.
        if(!Api.isCurrentOfficeTest()||!token.equals(new Vault(context).token()))return Outcome.EMPTY;
        Pending pending=read(context,token);
        if(pending==null)return Outcome.EMPTY;
        if(pending.blockedStatus()!=0&&!manual)return Outcome.BLOCKED;
        try{
            JSONObject response=new Api().call("reports",token,pending.payload());
            if(!response.getBoolean("ok")||!CONTRACT.equals(response.getString("contract"))||
                !event(pending.payload()).equals(response.getJSONObject("receipt").getString("event_id")))
                throw new IOException("Invalid receipt");
            if(!token.equals(new Vault(context).token()))return Outcome.BLOCKED;
            synchronized(ReportOutbox.class){
                Pending current=read(context,token);
                if(current!=null&&event(current.payload()).equals(event(pending.payload())))clear(context);
            }
            return Outcome.RECEIVED;
        }catch(Api.Failure error){
            if(error.status==400||error.status==401||error.status==403||error.status==404||error.status==409||
                error.status==413||error.status==415||error.status==422){
                synchronized(ReportOutbox.class){
                    Pending current=read(context,token);
                    if(current!=null&&event(current.payload()).equals(event(pending.payload())))
                        write(context,token,new Pending(pending.payload(),error.status));
                }
                return Outcome.BLOCKED;
            }
            return Outcome.RETRY;
        }catch(IOException error){return Outcome.RETRY;}
    }
}
