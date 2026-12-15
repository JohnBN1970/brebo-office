package nl.brebobv.onsite;

import android.Manifest;
import android.app.Activity;
import android.app.AlertDialog;
import android.content.pm.PackageManager;
import android.media.*;
import android.widget.*;
import org.json.*;
import java.io.*;
import java.nio.*;
import java.nio.charset.StandardCharsets;
import java.util.Objects;

/** Foreground 16 kHz PCM capture, bounded local playback and consent-bound language preview. */
final class VoiceCaptureDialog {
    interface UseTranscript { void accept(String original,String language); }
    interface AttachVoice { void accept(byte[] wave); }
    private final Activity activity;
    private final String project;
    private final UseTranscript onUse;
    private final AttachVoice onAttach;
    private AlertDialog dialog;
    private AudioRecord recorder;
    private MediaPlayer player;
    private File playbackFile;
    private TextView status,result;
    private Button record,stop,play,discard,translate,use,attach,useBoth;
    private byte[] wave;
    private String sourceText,detectedLanguage;
    private volatile boolean recording;
    private boolean processing;
    private volatile int generation;

    VoiceCaptureDialog(Activity activity){this(activity,null,null);}
    VoiceCaptureDialog(Activity activity,String project,UseTranscript onUse){this(activity,project,onUse,null);}
    VoiceCaptureDialog(Activity activity,String project,UseTranscript onUse,AttachVoice onAttach){
        this.activity=activity;this.project=project;this.onUse=onUse;this.onAttach=onAttach;
    }

    void show(){
        close();
        File[] old=activity.getCacheDir().listFiles((dir,name)->name.startsWith("onsite-voice-")&&(name.endsWith(".wav")||name.endsWith(".m4a")));
        if(old!=null)for(File file:old)file.delete();
        LinearLayout layout=new LinearLayout(activity);layout.setOrientation(LinearLayout.VERTICAL);
        int inset=Math.round(20*activity.getResources().getDisplayMetrics().density);layout.setPadding(inset,inset,inset,inset);
        status=new TextView(activity);status.setText("Geen opname");layout.addView(status);
        record=button(layout,"Opnemen",this::start);
        stop=button(layout,"Stop opnemen",this::stop);
        play=button(layout,"Terugluisteren",this::play);
        discard=button(layout,"Verwijder opname",()->{clearAudio();status.setText("Geen opname");controls();});
        if(project!=null&&Api.isCurrentOfficeTest()){
            TextView guidance=new TextView(activity);
            guidance.setText("Spreek in je eigen taal. Gebruik de opname in het bericht en verstuur het origineel. CompanyControl verwerkt de taal automatisch zodra die verwerking is vrijgegeven.");
            layout.addView(guidance);
            if(onAttach!=null)attach=button(layout,"Gebruik opname in bericht",()->{
                if(wave==null||recorder!=null||player!=null||processing)return;
                byte[] audio=wave.clone();
                close();onAttach.accept(audio);
            });
            translate=button(layout,"Optioneel: handmatig naar tekst",()->new AlertDialog.Builder(activity)
                .setTitle("Opname laten verwerken?")
                .setMessage("De opname wordt via CompanyControl naar de goedgekeurde AI-taalservice gestuurd. Controleer het transcript en de vertaling.")
                .setNegativeButton("Annuleren",null).setPositiveButton("Herkennen en vertalen",(d,w)->process()).show());
            result=new TextView(activity);layout.addView(result);
            if(onAttach!=null&&onUse!=null)useBoth=button(layout,"Gebruik tekst én originele opname in melding",()->{
                if(sourceText==null||wave==null||processing||player!=null)return;
                String text=sourceText,lang=detectedLanguage;byte[] audio=wave.clone();
                close();onAttach.accept(audio);onUse.accept(text,lang);
            });
            use=button(layout,"Gebruik oorspronkelijke tekst in melding",()->{
                if(sourceText!=null&&onUse!=null){String text=sourceText,lang=detectedLanguage;close();onUse.accept(text,lang);}
            });
        }
        TextView info=new TextView(activity);
        info.setText(project==null?"Maximaal 30 seconden. Lokale opname; sluit om deze te verwijderen.":
            onAttach==null?"Maximaal 30 seconden. Verwerking alleen na jouw bevestiging; originele tekst blijft leidend.":
            "Maximaal 30 seconden. Voeg de opname bewust toe als bijlage. Pas bij Verzenden wordt deze privé in het projectdossier opgeslagen, zonder AI-verwerking. Tekstherkenning is een afzonderlijke keuze.");
        layout.addView(info);
        ScrollView scroll=new ScrollView(activity);scroll.addView(layout);
        dialog=new AlertDialog.Builder(activity).setTitle("Inspreken").setView(scroll).setNegativeButton("Sluiten",null).create();
        dialog.setOnDismissListener(d->{clearAudio();dialog=null;});
        controls();dialog.show();
    }
    private Button button(LinearLayout layout,String label,Runnable action){
        Button b=new Button(activity);b.setText(label);b.setAllCaps(false);b.setOnClickListener(v->action.run());layout.addView(b);return b;
    }
    private void start(){
        if(activity.checkSelfPermission(Manifest.permission.RECORD_AUDIO)!=PackageManager.PERMISSION_GRANTED){
            status.setText("Microfoontoegang geweigerd.");return;
        }
        clearAudio();
        try{
            int min=AudioRecord.getMinBufferSize(16000,AudioFormat.CHANNEL_IN_MONO,AudioFormat.ENCODING_PCM_16BIT);
            if(min<=0)throw new IOException("PCM recording unavailable");
            AudioRecord source=new AudioRecord(MediaRecorder.AudioSource.MIC,16000,AudioFormat.CHANNEL_IN_MONO,
                AudioFormat.ENCODING_PCM_16BIT,Math.max(min,8192));
            if(source.getState()!=AudioRecord.STATE_INITIALIZED){source.release();throw new IOException("PCM recording unavailable");}
            try{source.startRecording();}catch(RuntimeException e){source.release();throw e;}
            recorder=source;recording=true;int request=++generation;
            status.setText("Opname actief");controls();
            new Thread(()->readAudio(source,request),"onsite-foreground-recorder").start();
        }catch(Exception e){clearAudio();status.setText("Opnemen niet gelukt.");controls();}
    }
    private void readAudio(AudioRecord source,int request){
        ByteArrayOutputStream pcm=new ByteArrayOutputStream();short[] samples=new short[2048];
        boolean failed=false;
        try{
            while(recording&&request==generation&&pcm.size()<960000){
                int max=Math.min(samples.length,(960000-pcm.size())/2);
                int n=source.read(samples,0,max);
                if(n<0){if(recording)failed=true;break;}
                for(int i=0;i<n;i++){pcm.write(samples[i]&255);pcm.write((samples[i]>>>8)&255);}
            }
        }catch(Exception e){failed=true;}
        finally{
            try{source.stop();}catch(RuntimeException ignored){}
            source.release();
        }
        byte[] captured=null;
        if(!failed)try{captured=canonicalWave(pcm.toByteArray());}catch(Exception ignored){}
        byte[] data=captured;
        activity.runOnUiThread(()->{
            if(dialog==null||request!=generation)return;
            recording=false;recorder=null;wave=data;
            status.setText(data==null?"Geen bruikbare opname.":"Lokale opname gereed · "+((data.length-44)/32000)+" s");controls();
        });
    }
    static byte[] canonicalWave(byte[] pcm)throws IOException{
        if(pcm.length<6400||pcm.length>960000||pcm.length%2!=0)throw new IOException("Audio duration invalid");
        ByteBuffer data=ByteBuffer.allocate(44+pcm.length).order(ByteOrder.LITTLE_ENDIAN);
        data.put("RIFF".getBytes(StandardCharsets.US_ASCII)).putInt(36+pcm.length);
        data.put("WAVEfmt ".getBytes(StandardCharsets.US_ASCII)).putInt(16);
        data.putShort((short)1).putShort((short)1).putInt(16000).putInt(32000).putShort((short)2).putShort((short)16);
        data.put("data".getBytes(StandardCharsets.US_ASCII)).putInt(pcm.length).put(pcm);
        return data.array();
    }
    private void stop(){
        recording=false;
        AudioRecord source=recorder;if(source!=null)try{source.stop();}catch(RuntimeException ignored){}
        controls();
    }
    private void play(){
        if(player!=null){stopPlayer();controls();return;}
        if(wave==null||recorder!=null)return;
        try{
            playbackFile=File.createTempFile("onsite-voice-",".wav",activity.getCacheDir());
            try(FileOutputStream output=new FileOutputStream(playbackFile)){output.write(wave);}
            player=new MediaPlayer();player.setDataSource(playbackFile.getAbsolutePath());
            player.setOnCompletionListener(p->{if(p==player){stopPlayer();controls();}});
            player.setOnErrorListener((p,what,extra)->{if(p==player){stopPlayer();status.setText("Afspelen mislukt.");controls();}return true;});
            player.prepare();player.start();
        }catch(Exception e){stopPlayer();status.setText("Afspelen niet gelukt.");}
        controls();
    }
    private void process(){
        if(wave==null||processing||recorder!=null||project==null||!Api.isCurrentOfficeTest())return;
        final String token;
        try{token=new Vault(activity).token();if(token==null)throw new IOException("Unlinked");}
        catch(Exception e){status.setText("Toestel niet gekoppeld.");return;}
        final int request=generation;byte[] audio=wave;processing=true;status.setText("Taal herkennen en vertalen…");controls();
        new Thread(()->{
            try{
                JSONObject input=new JSONObject().put("contract","onsite-employee-language-v1")
                    .put("processing_consent",true).put("action","report_speech").put("project_id",project)
                    .put("audio_base64",android.util.Base64.encodeToString(audio,android.util.Base64.NO_WRAP));
                JSONObject response=new Api().call("language",token,input);
                if(!response.getBoolean("ok")||!"onsite-employee-language-v1".equals(response.getString("contract")))throw new JSONException("Invalid language response");
                JSONObject data=response.getJSONObject("result");
                if(!data.getBoolean("human_review_required")||!"nl".equals(data.getString("target_language")))throw new JSONException("Invalid language proposal");
                String original=data.isNull("source_text")?null:data.getString("source_text");
                String translated=data.isNull("translated_text")?null:data.getString("translated_text");
                JSONArray detected=data.getJSONArray("detected_languages");
                String language=detected.length()==1?detected.getString(0):null;
                activity.runOnUiThread(()->{
                    if(!current(request,token))return;
                    processing=false;sourceText=original;detectedLanguage=language;
                    result.setText("Herkende taal: "+(language==null?"onzeker of meerdere talen":language)+"\n\nOrigineel:\n"+
                        (original==null?"Geen bruikbare transcriptie":original)+"\n\nVoorstel Nederlands:\n"+
                        (translated==null?"Vertaling onzeker of niet ondersteund.":translated));
                    status.setText("Controleer het transcript en de vertaling.");controls();
                });
            }catch(Exception e){activity.runOnUiThread(()->{if(current(request,token)){
                processing=false;
                String message="De taalservice kon de opname niet verwerken.";
                if(e instanceof Api.Failure){int code=((Api.Failure)e).status;
                    if(code==401||code==403)message="Geen toegang tot de taalservice voor dit toestel of project.";
                    else if(code==413||code==422)message="De taalservice accepteert deze opname niet. Neem opnieuw op.";
                    else if(code==503)message="Taalservice niet beschikbaar of nog niet vrijgegeven. Controleer de taalstatus in CompanyControl.";
                }
                status.setText(message+" Geen projectmelding verzonden. Voeg de originele opname toe of dicteer in het berichtveld.");controls();
            }});}
        },"onsite-language-preview").start();
    }
    private boolean current(int request,String token){
        try{return dialog!=null&&request==generation&&!activity.isFinishing()&&Objects.equals(token,new Vault(activity).token());}
        catch(Exception e){return false;}
    }
    private void stopPlayer(){
        if(player!=null){player.release();player=null;}
        if(playbackFile!=null){playbackFile.delete();playbackFile=null;}
    }
    private void controls(){
        if(record==null)return;
        record.setEnabled(recorder==null&&player==null&&!processing);
        stop.setEnabled(recorder!=null&&recording);
        play.setEnabled(wave!=null&&recorder==null&&!processing);
        play.setText(player==null?"Terugluisteren":"Stop afspelen");
        discard.setEnabled(wave!=null&&recorder==null&&!processing);
        if(attach!=null)attach.setEnabled(wave!=null&&recorder==null&&player==null&&!processing);
        if(translate!=null)translate.setEnabled(wave!=null&&recorder==null&&player==null&&!processing);
        if(use!=null)use.setEnabled(sourceText!=null&&onUse!=null&&!processing);
        if(useBoth!=null)useBoth.setEnabled(sourceText!=null&&wave!=null&&recorder==null&&player==null&&!processing);
    }
    private void clearAudio(){
        generation++;recording=false;
        AudioRecord source=recorder;recorder=null;
        if(source!=null)try{source.stop();}catch(RuntimeException ignored){}
        stopPlayer();wave=null;processing=false;sourceText=null;detectedLanguage=null;
        if(result!=null)result.setText("");
    }
    void close(){
        clearAudio();if(dialog!=null){AlertDialog old=dialog;dialog=null;old.dismiss();}
    }
}
