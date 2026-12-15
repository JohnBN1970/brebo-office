package nl.brebobv.onsite;

import org.json.*;
import java.io.*;
import java.nio.charset.StandardCharsets;
import java.util.Arrays;
import java.util.Base64;
import java.util.Locale;

/** Bounded, explicitly chosen attachments for the existing v1 report contract. */
final class ReportAttachments {
    static final int MAX_PDF=3_000_000;
    static final int MAX_IMAGE=30_000_000;
    static final int MAX_ATTACHMENTS=2;
    static final class Pdf {
        final String filename;
        private final byte[] bytes;
        Pdf(String filename,byte[] bytes) throws IOException {
            if(filename==null||filename.isEmpty()||!filename.equals(filename.trim())
                ||filename.getBytes(StandardCharsets.UTF_8).length>200
                ||filename.contains("/")||filename.contains("\\")
                ||filename.chars().anyMatch(c->c<32||c==127)
                ||!filename.toLowerCase(Locale.ROOT).endsWith(".pdf")
                ||bytes==null||bytes.length<5||bytes.length>MAX_PDF
                ||!new String(bytes,0,5,StandardCharsets.US_ASCII).equals("%PDF-")
                ||!new String(bytes,Math.max(0,bytes.length-1024),Math.min(1024,bytes.length),
                    StandardCharsets.ISO_8859_1).contains("%%EOF"))
                throw new IOException("Kies een geldig PDF-bestand van maximaal 3 MB.");
            this.filename=filename;this.bytes=bytes.clone();
        }
        JSONObject json() throws JSONException {
            return new JSONObject().put("filename",filename).put("base64",Base64.getEncoder().encodeToString(bytes));
        }
    }

    /** The provider's size metadata is not trusted. Read at most limit + 1 bytes. */
    static byte[] read(InputStream input,int limit) throws IOException {
        if(input==null||limit<1||limit>MAX_IMAGE)throw new IOException("Bestand niet beschikbaar.");
        ByteArrayOutputStream data=new ByteArrayOutputStream();
        byte[] part=new byte[8192];
        while(data.size()<=limit){
            int n=input.read(part,0,Math.min(part.length,limit+1-data.size()));
            if(n<0)break;
            if(n==0){int next=input.read();if(next<0)break;data.write(next);}
            else data.write(part,0,n);
            if(data.size()>limit)throw new IOException("Bestand te groot.");
        }
        if(data.size()==0)throw new IOException("Leeg bestand.");
        return data.toByteArray();
    }
    static int count(int photos,Pdf pdf,byte[] voice){
        return photos+(pdf==null?0:1)+(voice==null?0:1);
    }
    static JSONObject append(JSONObject report,int photos,Pdf pdf,byte[] voice) throws Exception {
        if(photos<0||count(photos,pdf,voice)>MAX_ATTACHMENTS)
            throw new IllegalArgumentException("Maximaal 2 bijlagen per melding.");
        if(pdf!=null)report.put("documents",new JSONArray().put(pdf.json()));
        if(voice!=null){
            if(voice.length<6444||voice.length>960044||
                !Arrays.equals(voice,VoiceCaptureDialog.canonicalWave(Arrays.copyOfRange(voice,44,voice.length))))
                throw new IllegalArgumentException("Ongeldige spraakopname.");
            report.put("voice",Base64.getEncoder().encodeToString(voice));
        }
        if(report.toString().getBytes(StandardCharsets.UTF_8).length>ReportOutbox.LIMIT)
            throw new IllegalArgumentException("Melding te groot. Verwijder een bijlage.");
        return report;
    }
}
