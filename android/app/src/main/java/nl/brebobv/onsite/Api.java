package nl.brebobv.onsite;

import org.json.*;
import java.net.*;
import java.io.*;
import java.nio.charset.StandardCharsets;

final class Api {
    static final class Failure extends IOException {
        final int status;
        Failure(int status) { super("Office-verzoek mislukt (" + status + ")."); this.status = status; }
    }
    static URL endpoint(String base, String path) throws MalformedURLException {
        URL url = new URL(base);
        if (!"https".equals(url.getProtocol()) || url.getUserInfo() != null || url.getQuery() != null || url.getRef() != null)
            throw new MalformedURLException("Alleen een HTTPS Office-adres is toegestaan.");
        return new URL(base.replaceAll("/+$", "") + "/api/onsite/v1/" + path);
    }
    static boolean isCurrentOfficeTest() {
        return "https://office-test.brebobv.nl/office-test".equals(BuildConfig.API_BASE_URL);
    }
    byte[] downloadWorkPackage(String token,String project,String node,int revision,String document) throws Exception {
        if(!isCurrentOfficeTest() || token==null || !project.matches("[1-9][0-9]{0,18}") ||
            !node.matches("[1-9][0-9]{0,18}") || revision<1 || !document.matches("[1-9][0-9]{0,18}"))
            throw new IOException("Ongeldige werkpakketselectie.");
        URL url=endpoint(BuildConfig.API_BASE_URL,"work-packages?project_id="+project+"&wbs_node_id="+node+
            "&release_revision="+revision+"&document_id="+document);
        HttpURLConnection c=(HttpURLConnection)url.openConnection();
        c.setInstanceFollowRedirects(false);c.setUseCaches(false);c.setConnectTimeout(15000);c.setReadTimeout(30000);
        c.setRequestProperty("Authorization","Bearer "+token);c.setRequestProperty("Accept","application/octet-stream");
        int limit=25*1024*1024;
        try{
            int code=c.getResponseCode();
            if(code!=200)throw new Failure(code);
            String type=c.getContentType();
            if(type==null || !"application/octet-stream".equalsIgnoreCase(type.split(";",2)[0].trim()) || c.getContentLengthLong()>limit)
                throw new IOException("Ongeldig document.");
            try(InputStream in=c.getInputStream()){
                ByteArrayOutputStream data=new ByteArrayOutputStream();byte[] buffer=new byte[8192];int n;
                while((n=in.read(buffer))!=-1){if(data.size()>limit-n)throw new IOException("Document te groot.");data.write(buffer,0,n);}
                return data.toByteArray();
            }
        }finally{c.disconnect();}
    }
    JSONArray officeMessages(String token)throws Exception{
        if(!isCurrentOfficeTest()||token==null)throw new IOException("Berichten alleen op gekoppeld Office-test.");
        return OfficeMessageContract.list(call("reports?mailbox=1",token,null));
    }
    void acknowledgeOfficeMessages(String token,java.util.List<String> ids,String action)throws Exception{
        if(!isCurrentOfficeTest()||token==null)throw new IOException("Berichten alleen op gekoppeld Office-test.");
        OfficeMessageContract.validateReceipt(call("reports?mailbox=1",token,OfficeMessageContract.receipt(ids,action)),ids,action);
    }
    byte[] downloadOfficeMessage(String token,String message,JSONObject document)throws Exception{
        if(!isCurrentOfficeTest()||token==null||!OfficeMessageContract.messageId(message)||!OfficeMessageContract.document(document))
            throw new IOException("Ongeldige bijlage.");
        URL url=endpoint(BuildConfig.API_BASE_URL,"reports?mailbox=1&message_id="+message+"&document_id="+document.getString("id"));
        HttpURLConnection c=(HttpURLConnection)url.openConnection();
        c.setInstanceFollowRedirects(false);c.setUseCaches(false);c.setConnectTimeout(15000);c.setReadTimeout(30000);
        c.setRequestProperty("Authorization","Bearer "+token);c.setRequestProperty("Accept","application/octet-stream");
        int limit=document.getInt("byte_size");
        try{
            int code=c.getResponseCode();if(code!=200)throw new Failure(code);
            String type=c.getContentType();
            if(type==null||!"application/octet-stream".equalsIgnoreCase(type.split(";",2)[0].trim())||c.getContentLengthLong()>limit)
                throw new IOException("Ongeldige bijlage.");
            try(InputStream in=c.getInputStream()){
                ByteArrayOutputStream data=new ByteArrayOutputStream();byte[] buffer=new byte[8192];int n;
                while((n=in.read(buffer))!=-1){if(data.size()>limit-n)throw new IOException("Bijlage te groot.");data.write(buffer,0,n);}
                if(data.size()!=limit)throw new IOException("Onvolledige bijlage.");
                return data.toByteArray();
            }
        }finally{c.disconnect();}
    }
    JSONObject call(String path, String token, JSONObject body) throws Exception {
        if ((path.equals("work-packages") || path.equals("reports") || path.equals("reports?mailbox=1") || path.equals("language")) && !isCurrentOfficeTest()) throw new IOException("Werkplek alleen op Office-test.");

        HttpURLConnection c = (HttpURLConnection) endpoint(BuildConfig.API_BASE_URL, path).openConnection();
        c.setInstanceFollowRedirects(false);
        c.setUseCaches(false);
        c.setConnectTimeout(15000); c.setReadTimeout(path.equals("language")?100000:20000);
        c.setRequestProperty("Accept", "application/json");
        if (token != null) c.setRequestProperty("Authorization", "Bearer " + token);
        try {
            if (body != null) {
                c.setRequestMethod("POST"); c.setDoOutput(true);
                c.setRequestProperty("Content-Type", "application/json");
                try (OutputStream out = c.getOutputStream()) { out.write(body.toString().replace("\\/","/").getBytes(StandardCharsets.UTF_8)); }
            }
            int code = c.getResponseCode();
            if (code < 200 || code >= 300) throw new Failure(code);
            if(path.equals("reports")||path.equals("reports?mailbox=1")||path.equals("language")) {
                String type=c.getContentType();
                if(type==null||!"application/json".equalsIgnoreCase(type.split(";",2)[0].trim()))throw new IOException("Ongeldige ontvangstbevestiging.");
            }
            try (InputStream in = c.getInputStream()) {
                ByteArrayOutputStream buffer = new ByteArrayOutputStream();
                byte[] chunk = new byte[8192]; int n;
                while ((n=in.read(chunk))!=-1) { buffer.write(chunk,0,n); if(buffer.size()>1024*1024) throw new IOException("Office-antwoord is te groot."); }
                byte[] bytes = buffer.toByteArray();
                if (bytes.length > 1024 * 1024) throw new IOException("Office-antwoord is te groot.");
                return new JSONObject(new String(bytes, StandardCharsets.UTF_8));
            }
        } finally { c.disconnect(); }
    }
}
