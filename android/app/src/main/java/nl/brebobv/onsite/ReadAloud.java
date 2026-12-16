package nl.brebobv.onsite;

import android.app.Activity;
import android.os.Handler;
import android.os.Looper;
import android.speech.tts.TextToSpeech;
import android.speech.tts.Voice;
import java.nio.charset.StandardCharsets;
import java.util.ArrayList;
import java.util.List;
import java.util.Locale;
import java.util.Set;
import java.util.UUID;
import java.util.function.BooleanSupplier;
import java.util.function.Consumer;

/** Read the exact visible text with an installed, non-network system voice. */
final class ReadAloud {
    private final Activity activity;
    private final Handler main = new Handler(Looper.getMainLooper());
    private TextToSpeech engine;
    private int generation;

    ReadAloud(Activity activity) { this.activity=activity; }

    static boolean languageMatches(String requested,String offered) {
        if(requested==null||offered==null||
            !requested.matches("[A-Za-z]{2,8}(-[A-Za-z0-9]{1,8})*")||
            !offered.matches("[A-Za-z]{2,8}(-[A-Za-z0-9]{1,8})*"))return false;
        String wanted=requested.toLowerCase(Locale.ROOT),available=offered.toLowerCase(Locale.ROOT);
        String primary=wanted.split("-")[0];
        if("und".equals(primary)||"mul".equals(primary)||"zxx".equals(primary))return false;
        return wanted.equals(available)||(!wanted.contains("-")&&available.startsWith(wanted+"-"));
    }
    static boolean usable(String text) {
        return text!=null&&!text.trim().isEmpty()&&text.getBytes(StandardCharsets.UTF_8).length<=16000;
    }
    static List<String> chunks(String text,int max) {
        if(!usable(text)||max<2)throw new IllegalArgumentException("Invalid speech text");
        List<String> result=new ArrayList<>();
        for(int start=0;start<text.length();){
            int end=Math.min(text.length(),start+max);
            if(end<text.length()&&Character.isHighSurrogate(text.charAt(end-1)))end--;
            if(end<text.length()){
                int boundary=text.lastIndexOf(' ',end-1);
                if(boundary>=start+max/2)end=boundary+1;
            }
            result.add(text.substring(start,end));start=end;
        }
        return result;
    }

    void speak(String text,String language,BooleanSupplier stillCurrent,Consumer<String> status) {
        stop();
        if(!Api.isCurrentOfficeTest()||!usable(text)||!stillCurrent.getAsBoolean()){
            status.accept("Deze tekst kan niet worden voorgelezen.");return;
        }
        int request=generation;
        try{
            engine=new TextToSpeech(activity.getApplicationContext(),result->main.post(()->{
                if(request!=generation||engine==null)return;
                if(result!=TextToSpeech.SUCCESS||!stillCurrent.getAsBoolean()||activity.isFinishing()){
                    stop();status.accept("Systeemspraak niet beschikbaar.");return;
                }
                try{
                    Set<Voice> voices=engine.getVoices();
                    Voice chosen=null;
                    if(voices!=null)for(Voice voice:voices){
                        if(voice.isNetworkConnectionRequired()||voice.getFeatures()==null||
                            voice.getFeatures().contains(TextToSpeech.Engine.KEY_FEATURE_NOT_INSTALLED)||
                            !languageMatches(language,voice.getLocale().toLanguageTag()))continue;
                        if(chosen==null||voice.getLocale().toLanguageTag().equalsIgnoreCase(language))chosen=voice;
                        if(voice.getLocale().toLanguageTag().equalsIgnoreCase(language))break;
                    }
                    if(chosen==null||engine.setVoice(chosen)!=TextToSpeech.SUCCESS){
                        stop();status.accept("Geen passende lokale stem voor "+language+". Controleer de taalinstellingen.");return;
                    }
                    List<String> parts=chunks(text,Math.min(3500,TextToSpeech.getMaxSpeechInputLength()));
                    for(int i=0;i<parts.size();i++){
                        if(!stillCurrent.getAsBoolean()||engine.speak(parts.get(i),i==0?TextToSpeech.QUEUE_FLUSH:TextToSpeech.QUEUE_ADD,null,UUID.randomUUID().toString())==TextToSpeech.ERROR){
                            stop();status.accept("Voorlezen niet beschikbaar.");return;
                        }
                    }
                    status.accept("");
                }catch(RuntimeException error){stop();status.accept("Voorlezen niet beschikbaar.");}
            }));
        }catch(RuntimeException error){stop();status.accept("Systeemspraak niet beschikbaar.");}
    }
    void stop(){
        generation++;
        if(engine!=null){engine.stop();engine.shutdown();engine=null;}
    }
}
