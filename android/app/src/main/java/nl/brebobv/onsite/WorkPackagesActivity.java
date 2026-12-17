package nl.brebobv.onsite;

import android.app.Activity;
import android.app.AlertDialog;
import android.os.Bundle;
import android.os.ParcelFileDescriptor;
import android.graphics.Bitmap;
import android.graphics.BitmapFactory;
import android.graphics.pdf.PdfRenderer;
import android.view.ViewGroup;
import android.view.WindowManager;
import android.widget.*;
import org.json.*;
import java.io.File;
import java.io.FileOutputStream;
import java.nio.charset.StandardCharsets;
import java.util.Objects;
import java.util.concurrent.ExecutorService;
import java.util.concurrent.Executors;

/** Live, personal, revision-specific Office-test work packages. No external document sharing. */
public final class WorkPackagesActivity extends Activity {
    private final ExecutorService io = Executors.newSingleThreadExecutor();
    private final ExecutorService photoIo = Executors.newSingleThreadExecutor();
    private LinearLayout root;
    private ScrollView scroll;
    private String token;
    private volatile int generation;
    private int albumRequest;
    private boolean visible;
    private AlertDialog preview;
    private PdfRenderer pdf;
    private ParcelFileDescriptor pdfFd;
    private File pdfFile;
    private Bitmap rendered;
    private ReadAloud reader;
    private boolean mailbox;
    private android.media.MediaPlayer messageAudio;
    private File audioFile;

    @Override public void onCreate(Bundle state) {
        super.onCreate(state);
        getWindow().addFlags(WindowManager.LayoutParams.FLAG_SECURE);
        scroll = new ScrollView(this);
        root = new LinearLayout(this);
        root.setOrientation(LinearLayout.VERTICAL);
        int inset = dp(20);
        root.setPadding(inset,inset,inset,inset);
        scroll.addView(root);
        setContentView(scroll);
        reader=new ReadAloud(this);
        mailbox=getIntent().getBooleanExtra("office_mailbox",false);
    }
    @Override public void onResume() {
        super.onResume();
        visible = true;
        token = currentToken();
        if (token == null || !Api.isCurrentOfficeTest()) {
            clear("Werkpakketten alleen beschikbaar op gekoppeld Office-test.");
            return;
        }
        load();
    }
    @Override public void onPause() { if(reader!=null)reader.stop(); if(messageAudio!=null){try{messageAudio.pause();}catch(Exception ignored){}} super.onPause(); }
    @Override public void onStop() {
        visible=false; generation++; closePreview(); root.removeAllViews(); token=null;
        super.onStop();
        if (!isChangingConfigurations()) finish();
    }
    @Override public void onDestroy() { if(reader!=null)reader.stop(); closePreview(); io.shutdownNow(); photoIo.shutdownNow(); super.onDestroy(); }
    private int dp(int value) { return Math.round(value*getResources().getDisplayMetrics().density); }
    private void label(String value,int size) {
        TextView view=new TextView(this); view.setText(value); view.setTextSize(size);
        view.setPadding(0,dp(8),0,dp(8)); root.addView(view);
    }
    private void button(String text,Runnable action) {
        Button view=new Button(this);view.setText(text);view.setAllCaps(false);view.setOnClickListener(v->action.run());
        root.addView(view,new LinearLayout.LayoutParams(-1,-2));
    }
    private void clear(String title) { if(reader!=null)reader.stop(); root.removeAllViews();label(mailbox?"Ontvangen berichten":"Mijn werkpakketten",25);label(title,16); }
    private String currentToken() { try { return new Vault(this).token(); } catch(Exception e) { return null; } }
    private boolean current(int request,String expected) {
        return visible && request==generation && expected!=null && Objects.equals(expected,token) &&
            Objects.equals(expected,currentToken()) && !isFinishing();
    }
    private void load() {
        if(mailbox){loadMailbox();return;}
        int request=++generation;String expected=token;
        clear("Werkpakketten ophalen…");
        io.execute(()->{
            try {
                JSONObject result=new Api().call("work-packages",expected,null);
                if (!result.getBoolean("ok") || !"onsite-work-packages-v1".equals(result.getString("contract")))
                    throw new JSONException("Invalid work package contract");
                JSONArray packages=result.getJSONArray("packages");
                runOnUiThread(()->{
                    if(!current(request,expected)) return;
                    clear(packages.length()==0?"Geen persoonlijke werkpakketten toegewezen.":"Kies een werkpakket");
                    for(int i=0;i<packages.length();i++){
                        JSONObject p=packages.optJSONObject(i);
                        if(p!=null)button(p.optString("code")+" · "+p.optString("title"),()->showPackage(p));
                    }
                    button("Vernieuwen",this::load);
                });
            }catch(Exception e){
                runOnUiThread(()->{if(current(request,expected)){clear("Werkpakketten zijn niet beschikbaar.");button("Opnieuw",this::load);}});
            }
        });
    }
    private void loadMailbox(){
        int request=++generation;String expected=token;
        clear("Berichten ophalen…");
        io.execute(()->{
            try{
                JSONArray messages=new Api().officeMessages(expected);
                runOnUiThread(()->{
                    if(!current(request,expected))return;
                    clear(messages.length()==0?"Geen persoonlijke berichten.":"Kies een bericht");
                    button("Vernieuwen",this::loadMailbox);
                    java.util.List<String> pending=new java.util.ArrayList<>();
                    for(int i=0;i<messages.length();i++){
                        JSONObject m=messages.optJSONObject(i);
                        if(m==null)continue;
                        if(m.isNull("received_at"))pending.add(m.optString("message_id"));
                        String state=m.isNull("read_at")?"Ongelezen":"Gelezen";
                        button(state+" · "+m.optString("project_title")+" · "+m.optString("sent_at"),()->showMessage(m));
                    }
                    label("Maximaal 100 berichten, ongelezen eerst.",13);
                    if(!pending.isEmpty())io.execute(()->{
                        try{new Api().acknowledgeOfficeMessages(expected,pending,"received");}
                        catch(Exception e){runOnUiThread(()->{if(current(request,expected))Toast.makeText(this,"Ontvangst nog niet bevestigd. Vernieuw om opnieuw te proberen.",Toast.LENGTH_LONG).show();});}
                    });
                });
            }catch(Exception e){runOnUiThread(()->{if(current(request,expected)){clear("Berichten niet beschikbaar. Controleer Office-test-vrijgave en verbinding.");button("Opnieuw",this::loadMailbox);}});}
        });
    }
    private void showMessage(JSONObject m){
        if(!current(generation,token))return;
        final int request=++generation;
        final String expected=token;
        clear(m.optString("project_title"));
        button("Terug naar berichten",this::loadMailbox);
        label(m.optString("sender")+" · "+m.optString("sent_at")+" UTC",14);
        if(!m.isNull("reply_event_id"))label("Antwoord op jouw melding",14);
        JSONObject translation=m.optJSONObject("automatic_translation");
        String original=m.optString("body");
        String translated=translation==null||translation.isNull("text")?"":translation.optString("text","");
        if(translation!=null&&"translated".equals(translation.optString("status"))
            &&translation.optString("language").matches("[A-Za-z]{2,8}(-[A-Za-z0-9]{1,8})*")
            &&translation.optString("language").length()<=8&&!translated.trim().isEmpty()
            &&translated.getBytes(java.nio.charset.StandardCharsets.UTF_8).length<=4000){
            label(translated,18);
            label("Automatisch vertaald · AI-voorstel",13);
            button("Origineel tonen",()->new android.app.AlertDialog.Builder(this).setTitle("Origineel").setMessage(original).setPositiveButton("Sluiten",null).show());
            label("Controleer het origineel bij maten en veiligheidsinstructies.",13);
        }else{
            label(original,18);
            if(translation!=null)label("pending".equals(translation.optString("status"))?"Vertaling wordt voorbereid.":"Vertaling niet beschikbaar; origineel getoond.",13);
        }
        JSONArray docs=m.optJSONArray("documents");
        java.util.List<JSONObject> photos=new java.util.ArrayList<>();
        if(docs!=null)for(int i=0;i<docs.length();i++){
            JSONObject doc=docs.optJSONObject(i);
            if(doc==null)continue;
            if(OfficeMessageContract.isPhoto(doc))photos.add(doc);
            else button(doc.optString("title"),()->openMessageDocument(m,doc));
        }
        if(!photos.isEmpty()){
            label("Fotoalbum · "+photos.size(),18);
            LinearLayout row=null;
            for(int i=0;i<photos.size();i++){
                final int index=i;
                JSONObject doc=photos.get(i);
                if(i%2==0){
                    row=new LinearLayout(this);row.setOrientation(LinearLayout.HORIZONTAL);
                    root.addView(row,new LinearLayout.LayoutParams(-1,-2));
                }
                ImageView tile=new ImageView(this);
                tile.setScaleType(ImageView.ScaleType.CENTER_INSIDE);
                tile.setImageResource(android.R.drawable.ic_menu_gallery);
                tile.setContentDescription("Open foto "+doc.optString("title"));
                LinearLayout.LayoutParams size=new LinearLayout.LayoutParams(0,dp(132),1);
                size.setMargins(dp(4),dp(4),dp(4),dp(4));row.addView(tile,size);
                tile.setOnClickListener(v->openMessagePhoto(m,photos,index));
                photoIo.execute(()->{
                    if(request!=generation||Thread.currentThread().isInterrupted())return;
                    try{
                        byte[] bytes=new Api().downloadOfficeMessage(expected,m.getString("message_id"),doc);
                        Bitmap thumb=decodePhoto(bytes,480);
                        runOnUiThread(()->{
                            if(current(request,expected)&&tile.isAttachedToWindow())tile.setImageBitmap(thumb);
                            else thumb.recycle();
                        });
                    }catch(Exception e){runOnUiThread(()->{
                        if(current(request,expected))tile.setContentDescription("Foto niet beschikbaar; tik om opnieuw te proberen. "+doc.optString("title"));
                    });}
                });
            }
        }
        if(m.isNull("read_at"))button("Ik heb dit gelezen",()->acknowledgeMessage(m));
        else label("Gelezen",16);
        label("Leesbevestiging is geen uren- of werkgoedkeuring.",13);
    }
    private void acknowledgeMessage(JSONObject m){
        int request=++generation;String expected=token;
        clear("Leesbevestiging verzenden…");
        io.execute(()->{
            try{
                new Api().acknowledgeOfficeMessages(expected,java.util.Collections.singletonList(m.getString("message_id")),"read");
                runOnUiThread(()->{if(current(request,expected))loadMailbox();});
            }catch(Exception e){runOnUiThread(()->{if(current(request,expected)){showMessage(m);label("Leesbevestiging niet verzonden. Probeer opnieuw.",16);}});}
        });
    }
    private void openMessageDocument(JSONObject m,JSONObject doc){
        int request=++generation;String expected=token;
        clear("Bijlage ophalen…");
        io.execute(()->{
            try{
                byte[] data=new Api().downloadOfficeMessage(expected,m.getString("message_id"),doc);
                runOnUiThread(()->{
                    if(!current(request,expected))return;
                    showMessage(m);
                    try{showPreview(doc,data);}catch(Exception e){closePreview();label("Bijlage kan niet worden weergegeven.",16);}
                });
            }catch(Exception e){runOnUiThread(()->{if(current(request,expected)){showMessage(m);label("Bijlage niet beschikbaar. Vernieuw de vrijgave.",16);}});}
        });
    }
    private static Bitmap decodePhoto(byte[] data,int max)throws Exception{
        BitmapFactory.Options options=new BitmapFactory.Options();options.inJustDecodeBounds=true;
        BitmapFactory.decodeByteArray(data,0,data.length,options);
        if(options.outWidth<1||options.outHeight<1)throw new IllegalArgumentException("Invalid image");
        int sample=1;while(Math.max(options.outWidth,options.outHeight)/sample>max)sample*=2;
        options.inSampleSize=sample;options.inJustDecodeBounds=false;
        Bitmap bitmap=BitmapFactory.decodeByteArray(data,0,data.length,options);
        if(bitmap==null)throw new IllegalArgumentException("Invalid image");
        return bitmap;
    }
    private void openMessagePhoto(JSONObject m,java.util.List<JSONObject> photos,int index){
        if(!current(generation,token)||index<0||index>=photos.size())return;
        closePreview();
        int request=generation, sequence=++albumRequest;String expected=token;JSONObject doc=photos.get(index);
        Toast.makeText(this,"Foto ophalen…",Toast.LENGTH_SHORT).show();
        io.execute(()->{
            try{
                byte[] data=new Api().downloadOfficeMessage(expected,m.getString("message_id"),doc);
                runOnUiThread(()->{
                    if(!current(request,expected)||sequence!=albumRequest)return;
                    try{showPreview(doc,data,index>0?()->openMessagePhoto(m,photos,index-1):null,
                        index+1<photos.size()?()->openMessagePhoto(m,photos,index+1):null,(index+1)+" / "+photos.size());}
                    catch(Exception e){closePreview();Toast.makeText(this,"Foto niet beschikbaar.",Toast.LENGTH_LONG).show();}
                });
            }catch(Exception e){runOnUiThread(()->{if(current(request,expected)&&sequence==albumRequest)Toast.makeText(this,"Foto niet beschikbaar. Probeer opnieuw.",Toast.LENGTH_LONG).show();});}
        });
    }
    private void showPackage(JSONObject p) {
        if(!current(generation,token))return;
        root.removeAllViews();
        button("Terug naar werkpakketten",this::load);
        label(p.optString("code")+" · "+p.optString("title"),24);
        label("Project "+p.optString("project_id")+" · revisie "+p.optInt("release_revision"),14);
        label("Werkinstructie",20);label(p.optString("instructions"),17);
        readAloud("Origineel voorlezen",p.optString("instructions"),"nl");
        button("Vertaal naar mijn Office-taal",()->new AlertDialog.Builder(this).setTitle("Werkinstructie vertalen?")
            .setMessage("De actuele instructie wordt via de goedgekeurde Office-taalservice vertaald. Het origineel blijft leidend.")
            .setNegativeButton("Annuleren",null).setPositiveButton("Vertalen",(d,w)->translate(p)).show());
        if(p.isNull("acknowledged_at"))button("Ik heb deze revisie gelezen",()->acknowledge(p));
        else label("Instructie bevestigd",15);
        button("Melding, foto of materiaal",()->startActivity(new android.content.Intent(this,ProjectReportsActivity.class)
            .putExtra("project_id",p.optString("project_id")).putExtra("wbs_node_id",p.optString("wbs_node_id"))
            .putExtra("release_revision",p.optInt("release_revision")).putExtra("package_title",p.optString("code")+" · "+p.optString("title"))));
        label("Documenten",20);
        JSONArray docs=p.optJSONArray("documents");
        if(docs==null||docs.length()==0) label("Geen documenten vrijgegeven.",16);
        else for(int i=0;i<docs.length();i++){
            JSONObject doc=docs.optJSONObject(i);
            if(doc!=null)button(category(doc.optString("category"))+" · "+doc.optString("title"),()->openDocument(p,doc));
        }
    }
    private void readAloud(String title,String text,String language) {
        int request=generation;String expected=token;
        button(title,()->reader.speak(text,language,()->current(request,expected),message->{
            if(!message.isEmpty()&&current(request,expected))Toast.makeText(this,message,Toast.LENGTH_LONG).show();
        }));
        button("Stop voorlezen",()->reader.stop());
    }
    private String category(String kind) {
        switch(kind){
            case "drawing":return "Tekening";case "detail":return "Detail";
            case "product_sheet":return "Productblad";case "instruction":return "Werkinstructie";
            case "order_form":return "Bestelformulier";case "safety":return "Veiligheid";
            case "quality":return "Kwaliteit";default:return "Document";
        }
    }
    private void translate(JSONObject p) {
        int request=++generation;String expected=token;
        clear("Werkinstructie vertalen…");
        io.execute(()->{
            try{
                JSONObject input=new JSONObject().put("contract","onsite-employee-language-v1").put("processing_consent",true)
                    .put("action","instruction").put("project_id",p.getString("project_id"))
                    .put("wbs_node_id",p.getString("wbs_node_id")).put("release_revision",p.getInt("release_revision"));
                JSONObject response=new Api().call("language",expected,input);
                if(!response.getBoolean("ok")||!"onsite-employee-language-v1".equals(response.getString("contract")))throw new JSONException("Invalid language contract");
                JSONObject result=response.getJSONObject("result");
                if(!result.getBoolean("human_review_required")||!Objects.equals(p.getString("instructions"),result.getString("source_text")))
                    throw new JSONException("Instruction changed");
                runOnUiThread(()->{
                    if(!current(request,expected))return;
                    showPackage(p);
                    label("Vertaalvoorstel · "+result.optString("target_language"),20);
                    label(result.isNull("translated_text")?"Vertaling onzeker of niet ondersteund.":result.optString("translated_text"),17);
                    label("Controleer technische en veiligheidsinstructies met de uitvoerder.",14);
                    if("translated".equals(result.optString("status"))&&!result.isNull("translated_text"))
                        readAloud("Vertaling voorlezen",result.optString("translated_text"),result.optString("target_language"));
                });
            }catch(Exception e){
                runOnUiThread(()->{if(current(request,expected)){showPackage(p);label("Taalservice niet beschikbaar. Gebruik de originele instructie.",16);}});
            }
        });
    }
    private void acknowledge(JSONObject p) {
        int request=++generation;String expected=token;
        clear("Bevestiging verzenden…");
        io.execute(()->{
            try{
                JSONObject body=new JSONObject().put("action","acknowledge").put("project_id",p.getString("project_id"))
                    .put("wbs_node_id",p.getString("wbs_node_id")).put("release_revision",p.getInt("release_revision"));
                JSONObject result=new Api().call("work-packages",expected,body);
                if(!result.getBoolean("ok")||!result.getBoolean("acknowledged"))throw new JSONException("No receipt");
                runOnUiThread(()->{if(current(request,expected))load();});
            }catch(Exception e){
                runOnUiThread(()->{if(current(request,expected)){clear("Bevestiging niet verzonden. Controleer de actuele revisie.");button("Vernieuwen",this::load);}});
            }
        });
    }
    private void openDocument(JSONObject p,JSONObject doc) {
        int request=++generation;String expected=token;
        clear("Document ophalen…");
        io.execute(()->{
            try{
                byte[] data=new Api().downloadWorkPackage(expected,p.getString("project_id"),p.getString("wbs_node_id"),
                    p.getInt("release_revision"),doc.getString("id"));
                runOnUiThread(()->{
                    if(!current(request,expected))return;
                    showPackage(p);
                    try{showPreview(doc,data);}catch(Exception e){closePreview();label("Document kan niet worden weergegeven.",16);}
                });
            }catch(Exception e){
                runOnUiThread(()->{if(current(request,expected)){clear("Document niet beschikbaar.");button("Vernieuwen",this::load);}});
            }
        });
    }
    private void showPreview(JSONObject doc,byte[] data)throws Exception {showPreview(doc,data,null,null,null);}
    private void showPreview(JSONObject doc,byte[] data,Runnable previousPhoto,Runnable nextPhoto,String position)throws Exception {
        closePreview();
        String mime=doc.optString("mime_type");
        LinearLayout panel=new LinearLayout(this);panel.setOrientation(LinearLayout.VERTICAL);
        if("application/pdf".equals(mime)){
            File[] leftovers=getCacheDir().listFiles((dir,name)->name.startsWith("onsite-package-")&&name.endsWith(".pdf"));
            if(leftovers!=null)for(File old:leftovers)old.delete();
            pdfFile=File.createTempFile("onsite-package-",".pdf",getCacheDir());
            try(FileOutputStream output=new FileOutputStream(pdfFile)){output.write(data);}
            pdfFd=ParcelFileDescriptor.open(pdfFile,ParcelFileDescriptor.MODE_READ_ONLY);pdf=new PdfRenderer(pdfFd);
            // PdfRenderer owns the descriptor after construction.
            pdfFd=null;
            if(pdf.getPageCount()<1)throw new IllegalArgumentException("Empty PDF");
            ImageView image=new ImageView(this);image.setAdjustViewBounds(true);
            panel.addView(image,new LinearLayout.LayoutParams(-1,-2));
            LinearLayout controls=new LinearLayout(this);Button prev=new Button(this),next=new Button(this);TextView number=new TextView(this);
            prev.setText("Vorige");next.setText("Volgende");controls.addView(prev);controls.addView(number);controls.addView(next);panel.addView(controls);
            final int[] page={0};
            Runnable render=()->{
                try(PdfRenderer.Page source=pdf.openPage(page[0])){
                    float scale=Math.min(2f,2048f/Math.max(source.getWidth(),source.getHeight()));
                    Bitmap bitmap=Bitmap.createBitmap(Math.max(1,Math.round(source.getWidth()*scale)),Math.max(1,Math.round(source.getHeight()*scale)),Bitmap.Config.ARGB_8888);
                    bitmap.eraseColor(android.graphics.Color.WHITE);
                    source.render(bitmap,null,null,PdfRenderer.Page.RENDER_MODE_FOR_DISPLAY);
                    image.setImageBitmap(bitmap);if(rendered!=null)rendered.recycle();rendered=bitmap;
                    number.setText((page[0]+1)+" / "+pdf.getPageCount());prev.setEnabled(page[0]>0);next.setEnabled(page[0]+1<pdf.getPageCount());
                }catch(Exception e){number.setText("Pagina niet beschikbaar");}
            };
            prev.setOnClickListener(v->{if(page[0]>0){page[0]--;render.run();}});
            next.setOnClickListener(v->{if(page[0]+1<pdf.getPageCount()){page[0]++;render.run();}});
            render.run();
        }else if("image/jpeg".equals(mime)||"image/png".equals(mime)){
            rendered=decodePhoto(data,4096);
            AlbumPhotoView image=new AlbumPhotoView(rendered,previousPhoto,nextPhoto);
            panel.addView(image,new LinearLayout.LayoutParams(-1,Math.max(dp(240),getResources().getDisplayMetrics().heightPixels*2/3)));
            if(position!=null){
                LinearLayout controls=new LinearLayout(this);Button prev=new Button(this),forward=new Button(this);TextView number=new TextView(this);
                prev.setText("Vorige");forward.setText("Volgende");number.setText(position);
                prev.setEnabled(previousPhoto!=null);forward.setEnabled(nextPhoto!=null);
                prev.setOnClickListener(v->{if(previousPhoto!=null)previousPhoto.run();});forward.setOnClickListener(v->{if(nextPhoto!=null)nextPhoto.run();});
                controls.addView(prev,new LinearLayout.LayoutParams(0,-2,1));controls.addView(number);controls.addView(forward,new LinearLayout.LayoutParams(0,-2,1));panel.addView(controls);
            }
        }else if(mailbox&&"audio/wav".equals(mime)&&data.length<=960044){
            File[] leftovers=getCacheDir().listFiles((dir,name)->name.startsWith("onsite-office-audio-")&&name.endsWith(".wav"));
            if(leftovers!=null)for(File old:leftovers)old.delete();
            audioFile=File.createTempFile("onsite-office-audio-",".wav",getCacheDir());
            try(FileOutputStream output=new FileOutputStream(audioFile)){output.write(data);}
            messageAudio=new android.media.MediaPlayer();
            messageAudio.setDataSource(audioFile.getAbsolutePath());messageAudio.prepare();
            Button play=new Button(this),stop=new Button(this);
            play.setText("Spraakbericht afspelen");stop.setText("Stop");
            play.setOnClickListener(v->{try{messageAudio.seekTo(0);messageAudio.start();}catch(Exception e){Toast.makeText(this,"Afspelen niet gelukt.",Toast.LENGTH_SHORT).show();}});
            stop.setOnClickListener(v->{try{messageAudio.pause();messageAudio.seekTo(0);}catch(Exception ignored){}});
            panel.addView(play);panel.addView(stop);
        }else if("text/plain".equals(mime)&&data.length<=1024*1024){
            TextView text=new TextView(this);text.setText(new String(data,StandardCharsets.UTF_8));panel.addView(text);
        }else throw new IllegalArgumentException("Unsupported preview");
        ScrollView documentScroll=new ScrollView(this);documentScroll.addView(panel);
        preview=new AlertDialog.Builder(this).setTitle(doc.optString("title")).setView(documentScroll).setPositiveButton("Sluiten",null).create();
        preview.setOnDismissListener(d->{preview=null;releaseDocument();});
        preview.show();
        preview.getWindow().addFlags(WindowManager.LayoutParams.FLAG_SECURE);
        if(OfficeMessageContract.isPhoto(doc))preview.getWindow().setLayout(ViewGroup.LayoutParams.MATCH_PARENT,ViewGroup.LayoutParams.WRAP_CONTENT);
    }
    /** Bounded image matrix; pinch to zoom, drag when zoomed and swipe at fit scale. */
    private final class AlbumPhotoView extends ImageView {
        private final Bitmap bitmap;
        private final android.graphics.Matrix matrix=new android.graphics.Matrix();
        private final android.view.ScaleGestureDetector pinch;
        private final Runnable previous,next;
        private float fit=1f,zoom=1f,x,y,lastX,lastY,startX,startY;
        private boolean multi;
        AlbumPhotoView(Bitmap bitmap,Runnable previous,Runnable next){
            super(WorkPackagesActivity.this);this.bitmap=bitmap;this.previous=previous;this.next=next;
            setScaleType(ScaleType.MATRIX);setImageBitmap(bitmap);setBackgroundColor(android.graphics.Color.BLACK);
            setContentDescription("Projectfoto; knijp om in of uit te zoomen");
            pinch=new android.view.ScaleGestureDetector(WorkPackagesActivity.this,new android.view.ScaleGestureDetector.SimpleOnScaleGestureListener(){
                @Override public boolean onScale(android.view.ScaleGestureDetector detector){
                    float old=zoom;zoom=Math.max(1f,Math.min(6f,zoom*detector.getScaleFactor()));
                    float ratio=zoom/old;
                    x=detector.getFocusX()-(detector.getFocusX()-x)*ratio;
                    y=detector.getFocusY()-(detector.getFocusY()-y)*ratio;
                    apply();return true;
                }
            });
        }
        @Override protected void onSizeChanged(int w,int h,int oldW,int oldH){
            super.onSizeChanged(w,h,oldW,oldH);
            if(w>0&&h>0){fit=Math.min((float)w/bitmap.getWidth(),(float)h/bitmap.getHeight());zoom=1f;x=0;y=0;apply();}
        }
        private void apply(){
            float width=bitmap.getWidth()*fit*zoom,height=bitmap.getHeight()*fit*zoom;
            x=width<=getWidth()?(getWidth()-width)/2:Math.min(0,Math.max(getWidth()-width,x));
            y=height<=getHeight()?(getHeight()-height)/2:Math.min(0,Math.max(getHeight()-height,y));
            matrix.setScale(fit*zoom,fit*zoom);matrix.postTranslate(x,y);setImageMatrix(matrix);
        }
        @Override public boolean onTouchEvent(android.view.MotionEvent event){
            if(getParent()!=null)getParent().requestDisallowInterceptTouchEvent(true);
            pinch.onTouchEvent(event);
            switch(event.getActionMasked()){
                case android.view.MotionEvent.ACTION_DOWN:
                    startX=lastX=event.getX();startY=lastY=event.getY();multi=false;return true;
                case android.view.MotionEvent.ACTION_POINTER_DOWN: multi=true;return true;
                case android.view.MotionEvent.ACTION_MOVE:
                    if(!multi&&!pinch.isInProgress()&&zoom>1f){x+=event.getX()-lastX;y+=event.getY()-lastY;apply();}
                    lastX=event.getX();lastY=event.getY();return true;
                case android.view.MotionEvent.ACTION_UP:
                    if(!multi&&zoom<=1.01f&&Math.abs(event.getX()-startX)>dp(70)&&Math.abs(event.getY()-startY)<dp(60)){
                        Runnable action=event.getX()<startX?next:previous;if(action!=null)action.run();
                    }else if(!multi&&Math.abs(event.getX()-startX)<dp(8)&&Math.abs(event.getY()-startY)<dp(8))performClick();
                    if(getParent()!=null)getParent().requestDisallowInterceptTouchEvent(false);return true;
                case android.view.MotionEvent.ACTION_CANCEL:
                    if(getParent()!=null)getParent().requestDisallowInterceptTouchEvent(false);return true;
                default:return true;
            }
        }
        @Override public boolean performClick(){super.performClick();return true;}
    }
    private void closePreview(){
        AlertDialog dialog=preview;preview=null;
        if(dialog!=null)dialog.dismiss();releaseDocument();
    }
    private void releaseDocument(){
        if(messageAudio!=null){messageAudio.release();messageAudio=null;}
        if(audioFile!=null){audioFile.delete();audioFile=null;}
        if(pdf!=null){pdf.close();pdf=null;}
        if(pdfFd!=null){try{pdfFd.close();}catch(Exception ignored){}pdfFd=null;}
        if(pdfFile!=null){pdfFile.delete();pdfFile=null;}
        if(rendered!=null){rendered.recycle();rendered=null;}
    }
}
