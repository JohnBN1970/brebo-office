package nl.brebobv.onsite;

import android.app.*;
import android.content.*;
import android.graphics.*;
import android.net.Uri;
import android.os.Bundle;
import android.provider.MediaStore;
import android.provider.OpenableColumns;
import android.database.Cursor;
import android.text.InputFilter;
import android.view.View;
import android.view.WindowManager;
import android.widget.*;
import androidx.core.content.FileProvider;
import org.json.*;
import java.io.*;
import java.nio.charset.StandardCharsets;
import java.time.LocalDate;
import java.util.*;
import java.util.concurrent.ExecutorService;
import java.util.concurrent.Executors;

/** Employee report composer for assigned projects and exact personal work package revisions. */
public final class ProjectReportsActivity extends Activity {
    private static final String[] KINDS={"progress","question","defect","safety","material_request","ready"};
    private static final String[] LABELS={"Voortgang","Vraag","Gebrek","Veiligheidsmelding","Materiaalaanvraag","Gereedmelding"};
    private final ExecutorService io=Executors.newSingleThreadExecutor();
    private final List<String> projectIds=new ArrayList<>();
    private final List<byte[]> photos=new ArrayList<>();
    private ReportAttachments.Pdf document;
    private byte[] voiceAttachment;
    private String pickerProject;
    private LinearLayout root,composer,materialFields,photoRows,receipts;
    private Spinner projects,kind;
    private EditText original,language,material,quantity,unit,location;
    private TextView status,dateLabel;
    private Button send,retry,discard,cameraButton,galleryButton,pdfButton;
    private LocalDate neededOn=LocalDate.now();
    private String token,packageProject,packageNode,packageTitle;
    private int packageRevision;
    private boolean busy;
    private volatile boolean destroyed;
    private VoiceCaptureDialog voiceCapture;
    private File cameraFile;
    private Uri cameraUri;

    @Override public void onCreate(Bundle state){
        super.onCreate(state);
        getWindow().addFlags(WindowManager.LayoutParams.FLAG_SECURE);
        token=token();
        if(token==null||!Api.isCurrentOfficeTest()){finish();return;}
        packageProject=getIntent().getStringExtra("project_id");
        packageNode=getIntent().getStringExtra("wbs_node_id");
        packageTitle=getIntent().getStringExtra("package_title");
        packageRevision=getIntent().getIntExtra("release_revision",0);
        if(packageProject!=null&&(!validId(packageProject)||!validId(packageNode)||packageRevision<1)){finish();return;}
        ScrollView scroll=new ScrollView(this);root=new LinearLayout(this);
        root.setOrientation(LinearLayout.VERTICAL);root.setPadding(dp(20),dp(20),dp(20),dp(24));
        root.setFocusableInTouchMode(true);scroll.addView(root);
        scroll.setOnApplyWindowInsetsListener((v,insets)->{
            if(android.os.Build.VERSION.SDK_INT>=30){
                android.graphics.Insets bars=insets.getInsets(android.view.WindowInsets.Type.systemBars()|android.view.WindowInsets.Type.ime());
                v.setPadding(bars.left,bars.top,bars.right,bars.bottom);
            }else v.setPadding(insets.getSystemWindowInsetLeft(),insets.getSystemWindowInsetTop(),insets.getSystemWindowInsetRight(),insets.getSystemWindowInsetBottom());
            return insets;
        });
        setContentView(scroll);root.requestFocus();
        label(root,"Melding doorgeven",26);
        status=label(root,"Ontvangststatus ophalen…",15);
        retry=button(root,"Opnieuw verzenden",()->flush(true));
        discard=button(root,"Lokale melding verwijderen",()->new AlertDialog.Builder(this).setTitle("Lokale melding verwijderen?")
            .setMessage("Een eventueel al ontvangen melding in Office wordt niet verwijderd.")
            .setNegativeButton("Annuleren",null).setPositiveButton("Verwijderen",(d,w)->{
                if(!busy&&sameDevice()){busy=true;io.execute(()->{synchronized(SyncWorker.LOCK){if(sameDevice())ReportOutbox.clear(this);}runOnUiThread(()->{if(sameDevice()){busy=false;refreshPending();}});});}
            }).show());
        composer=column(root);
        label(composer,"Project en werkpakket",19);
        if(packageProject!=null){
            label(composer,packageTitle==null?"Werkpakket "+packageNode:packageTitle,18);
            label(composer,"Project "+packageProject+" · revisie "+packageRevision,14);
        }else{
            projects=new Spinner(this);
            List<String> names=new ArrayList<>();names.add("Kies project");projectIds.add("");
            try{
                JSONArray assigned=new JSONObject(Zones.prefs(this).getString("bootstrap","{}")).getJSONArray("projects");
                for(int i=0;i<assigned.length();i++){
                    JSONObject p=assigned.getJSONObject(i);
                    if(validId(p.optString("id"))){projectIds.add(p.getString("id"));names.add(p.getString("name"));}
                }
            }catch(Exception ignored){}
            projects.setAdapter(adapter(names));composer.addView(projects);
            String preferred=getIntent().getStringExtra("selected_project_id");
            if(preferred!=null){
                int index=projectIds.indexOf(preferred);
                if(index<=0){finish();return;}
                projects.setSelection(index);
            }
        }
        label(composer,"Soort melding",16);
        kind=new Spinner(this);kind.setAdapter(adapter(Arrays.asList(LABELS)));composer.addView(kind);
        original=field(composer,"Schrijf of dicteer een bericht",8000,false);
        button(composer,"Inspreken / spraakbericht",this::openSpeech);
        language=field(composer,"Taalcode (optioneel)",64,true);
        label(composer,"Gebruik iedere taal. Laat de taalcode leeg als deze onbekend is. Controleer AI-transcripties altijd.",13);
        materialFields=column(composer);
        label(materialFields,"Materiaal aanvragen",19);
        material=field(materialFields,"Materiaal / productcode",250,true);
        quantity=field(materialFields,"Hoeveelheid",12,true);
        quantity.setInputType(android.text.InputType.TYPE_CLASS_NUMBER|android.text.InputType.TYPE_NUMBER_FLAG_DECIMAL);
        unit=field(materialFields,"Eenheid",32,true);
        location=field(materialFields,"Afleverlocatie / woning",250,true);
        dateLabel=label(materialFields,"Gewenste leverdatum: "+neededOn,15);
        button(materialFields,"Datum kiezen",()->new DatePickerDialog(this,(view,y,m,d)->{
            neededOn=LocalDate.of(y,m+1,d);dateLabel.setText("Gewenste leverdatum: "+neededOn);
        },neededOn.getYear(),neededOn.getMonthValue()-1,neededOn.getDayOfMonth()).show());
        label(materialFields,"Dit is een aanvraag, geen bestelling.",13);
        kind.setOnItemSelectedListener(new AdapterView.OnItemSelectedListener(){
            public void onItemSelected(AdapterView<?> parent,View view,int position,long id){materialFields.setVisibility(position==4?View.VISIBLE:View.GONE);}
            public void onNothingSelected(AdapterView<?> parent){materialFields.setVisibility(View.GONE);}
        });
        materialFields.setVisibility(View.GONE);
        label(composer,"Bijlagen",19);photoRows=column(composer);
        cameraButton=button(composer,"Foto maken",this::takePhoto);
        galleryButton=button(composer,"Foto kiezen uit galerij",()->chooseFile(false));
        pdfButton=button(composer,"PDF toevoegen",()->chooseFile(true));
        label(composer,"Maximaal 2 bijlagen samen, één PDF tot 3 MB, spraak tot 30 seconden. Melding inclusief bijlagen maximaal 4,3 MB. Office verwijdert technische fotometadata.",13);
        send=button(composer,"Verzend naar CompanyControl",this::submit);
        label(root,"Mijn meldingen",20);receipts=column(root);
        button(root,"Ontvangsten vernieuwen",this::loadReceipts);
        refreshPending();loadReceipts();
        if(state==null&&getIntent().getBooleanExtra("start_with_voice",false))
            root.post(()->{if(!isFinishing()&&sameDevice()&&composer.getVisibility()==View.VISIBLE)openSpeech();});
    }
    private int dp(int value){return Math.round(value*getResources().getDisplayMetrics().density);}
    private static boolean validId(String value){return value!=null&&value.matches("[1-9][0-9]{0,18}");}
    private String token(){try{return new Vault(this).token();}catch(Exception e){return null;}}
    private boolean sameDevice(){return !destroyed&&token!=null&&token.equals(token());}
    private LinearLayout column(LinearLayout parent){LinearLayout view=new LinearLayout(this);view.setOrientation(LinearLayout.VERTICAL);parent.addView(view);return view;}
    private TextView label(LinearLayout parent,String value,int size){TextView t=new TextView(this);t.setText(value);t.setTextSize(size);t.setPadding(0,dp(8),0,dp(8));parent.addView(t);return t;}
    private Button button(LinearLayout parent,String value,Runnable action){Button b=new Button(this);b.setText(value);b.setAllCaps(false);b.setOnClickListener(v->action.run());parent.addView(b,new LinearLayout.LayoutParams(-1,-2));return b;}
    private ArrayAdapter<String> adapter(List<String> labels){ArrayAdapter<String> a=new ArrayAdapter<>(this,android.R.layout.simple_spinner_item,labels);a.setDropDownViewResource(android.R.layout.simple_spinner_dropdown_item);return a;}
    private EditText field(LinearLayout parent,String hint,int max,boolean single){EditText e=new EditText(this);e.setHint(hint);e.setSingleLine(single);e.setFilters(new InputFilter[]{new InputFilter.LengthFilter(max)});if(!single){e.setMinLines(4);e.setInputType(android.text.InputType.TYPE_CLASS_TEXT|android.text.InputType.TYPE_TEXT_FLAG_MULTI_LINE);}parent.addView(e,new LinearLayout.LayoutParams(-1,-2));return e;}
    private static String text(EditText field,int limit,boolean blank)throws Exception{
        String value=field.getText().toString();
        if(value.getBytes(StandardCharsets.UTF_8).length>limit||value.matches("(?s).*[\\x00-\\x08\\x0B\\x0C\\x0E-\\x1F\\x7F].*")||(!blank&&value.trim().isEmpty()))
            throw new IllegalArgumentException("Controleer de lengte en inhoud van de invoer.");
        return value;
    }
    private String selectedProject(){
        if(packageProject!=null)return packageProject;
        int index=projects.getSelectedItemPosition();
        return index>=0&&index<projectIds.size()?projectIds.get(index):"";
    }
    private int attachmentCount(){return ReportAttachments.count(photos.size(),document,voiceAttachment);}
    private JSONObject payload()throws Exception{
        String project=selectedProject();
        if(!validId(project))throw new IllegalArgumentException("Kies een project.");
        String category=KINDS[kind.getSelectedItemPosition()];
        String message=text(original,8000,true);String source=text(language,64,true).trim();
        if(!source.isEmpty()&&!source.matches("[A-Za-z]{2,8}(-[A-Za-z0-9]{1,8})*"))throw new IllegalArgumentException("Gebruik een geldige taalcode of laat leeg.");
        Object request=JSONObject.NULL;
        if(category.equals("material_request")){
            String q=text(quantity,12,false).replace(',','.').trim();
            if(!q.matches("(0|[1-9][0-9]{0,6})(\\.[0-9]{1,3})?")||new java.math.BigDecimal(q).signum()<=0)
                throw new IllegalArgumentException("Vul een positieve hoeveelheid in, met maximaal drie decimalen.");
            request=new JSONObject().put("material",text(material,250,false)).put("quantity",q)
                .put("unit",text(unit,32,false)).put("needed_on",neededOn.toString()).put("delivery_location",text(location,250,false));
        }
        if(message.trim().isEmpty()&&attachmentCount()==0&&request==JSONObject.NULL)throw new IllegalArgumentException("Schrijf een bericht, voeg een bijlage toe of vul een materiaalaanvraag in.");
        JSONArray images=new JSONArray();
        for(byte[] photo:photos)images.put(android.util.Base64.encodeToString(photo,android.util.Base64.NO_WRAP));
        JSONObject report=new JSONObject().put("contract",ReportOutbox.CONTRACT).put("event_id",UUID.randomUUID().toString())
            .put("project_id",project).put("wbs_node_id",packageNode==null?JSONObject.NULL:packageNode)
            .put("release_revision",packageNode==null?JSONObject.NULL:packageRevision).put("kind",category)
            .put("source_language",source.isEmpty()?JSONObject.NULL:source).put("original_text",message)
            .put("material_request",request).put("photos",images);
        return ReportAttachments.append(report,photos.size(),document,voiceAttachment);
    }
    private void refreshPending(){
        if(!sameDevice()){finish();return;}
        try{
            ReportOutbox.Pending pending=ReportOutbox.read(this,token);
            boolean waiting=pending!=null;
            composer.setVisibility(waiting?View.GONE:View.VISIBLE);
            retry.setVisibility(waiting?View.VISIBLE:View.GONE);discard.setVisibility(waiting?View.VISIBLE:View.GONE);
            retry.setEnabled(!busy);discard.setEnabled(!busy);
            if(waiting)status.setText(pending.blockedStatus()==0?"1 melding wacht op ontvangst.":"Melding vereist aandacht (Office "+pending.blockedStatus()+").");
            else if(status.getText().toString().startsWith("1 melding")||status.getText().toString().startsWith("Melding vereist")||status.getText().toString().startsWith("Ontvangststatus"))
                status.setText("Geen openstaande verzending.");
        }catch(Exception e){
            composer.setVisibility(View.GONE);retry.setVisibility(View.GONE);discard.setVisibility(View.VISIBLE);
            status.setText("Opgeslagen melding niet leesbaar. Controleer de koppeling.");
        }
    }
    private void submit(){
        if(busy||!sameDevice())return;
        try{
            JSONObject report=payload();
            busy=true;send.setEnabled(false);updateAttachmentControls();
            io.execute(()->{
                try{
                    synchronized(SyncWorker.LOCK){
                        if(!sameDevice())return;
                        ReportOutbox.enqueue(this,token,report);
                    }
                    runOnUiThread(()->{
                        if(!sameDevice())return;
                        busy=false;send.setEnabled(true);
                        original.setText("");language.setText("");material.setText("");quantity.setText("");unit.setText("");location.setText("");
                        photos.clear();document=null;voiceAttachment=null;showPhotos();refreshPending();flush(true);
                    });
                }catch(Exception e){runOnUiThread(()->{if(sameDevice()){busy=false;send.setEnabled(true);updateAttachmentControls();status.setText("Melding kon niet veilig worden opgeslagen.");refreshPending();}});}
            });
        }catch(Exception e){status.setText(e instanceof IllegalArgumentException?e.getMessage():"Melding kon niet veilig worden opgeslagen.");}
    }
    private void flush(boolean manual){
        if(busy||!sameDevice())return;
        busy=true;status.setText("Melding verzenden…");retry.setEnabled(false);discard.setEnabled(false);send.setEnabled(false);
        io.execute(()->{
            ReportOutbox.Outcome outcome;
            try{synchronized(SyncWorker.LOCK){outcome=ReportOutbox.flush(this,token,manual);}}
            catch(Exception e){outcome=ReportOutbox.Outcome.RETRY;}
            ReportOutbox.Outcome result=outcome;
            if(result==ReportOutbox.Outcome.RETRY)SyncWorker.schedule(this);
            runOnUiThread(()->{
                if(!sameDevice())return;
                busy=false;send.setEnabled(true);updateAttachmentControls();
                status.setText(result==ReportOutbox.Outcome.RECEIVED?"Ontvangen door CompanyControl.":result==ReportOutbox.Outcome.BLOCKED?"Melding vereist aandacht.":result==ReportOutbox.Outcome.EMPTY?"Geen openstaande verzending.":"Nog niet ontvangen. Veilig bewaard voor opnieuw verzenden.");
                refreshPending();loadReceipts();
            });
        });
    }
    private void loadReceipts(){
        if(!sameDevice())return;
        io.execute(()->{
            try{
                JSONObject response=new Api().call("reports",token,null);
                if(!response.getBoolean("ok")||!ReportOutbox.CONTRACT.equals(response.getString("contract")))throw new JSONException("Invalid receipt list");
                JSONArray list=response.getJSONArray("receipts");
                if(list.length()>100)throw new JSONException("Too many receipts");
                runOnUiThread(()->{
                    if(!sameDevice())return;
                    receipts.removeAllViews();
                    if(list.length()==0)label(receipts,"Geen ontvangen meldingen.",14);
                    for(int i=0;i<list.length();i++){
                        JSONObject item=list.optJSONObject(i);if(item==null)continue;
                        String title=item.optString("kind");
                        for(int j=0;j<KINDS.length;j++)if(KINDS[j].equals(title))title=LABELS[j];
                        label(receipts,title+" · "+(item.isNull("reviewed_at")?"Ontvangen "+item.optString("received_at"):"Beoordeeld "+item.optString("reviewed_at")),15);
                    }
                    refreshPending();
                });
            }catch(Exception e){runOnUiThread(()->{if(sameDevice()){receipts.removeAllViews();label(receipts,"Ontvangsten niet beschikbaar.",14);refreshPending();}});}
        });
    }
    private void openSpeech(){
        if(!sameDevice()||busy||composer.getVisibility()!=View.VISIBLE)return;
        String project=selectedProject();
        if(!validId(project)){status.setText("Kies eerst een project.");return;}
        if(checkSelfPermission(android.Manifest.permission.RECORD_AUDIO)!=android.content.pm.PackageManager.PERMISSION_GRANTED){
            requestPermissions(new String[]{android.Manifest.permission.RECORD_AUDIO},72);return;
        }
        if(voiceCapture!=null)voiceCapture.close();
        voiceCapture=new VoiceCaptureDialog(this,project,(source,detected)->{
            if(!sameDevice()||busy||!project.equals(selectedProject()))return;
            boolean empty=original.getText().toString().trim().isEmpty();
            original.setText(empty?source:original.getText().toString()+"\n"+source);
            language.setText(empty&&detected!=null?detected:"");
        },(attachmentCount()<2||voiceAttachment!=null)?audio->{
            if(!sameDevice()||busy||!project.equals(selectedProject())||
                (attachmentCount()>=2&&voiceAttachment==null))return;
            voiceAttachment=audio;showPhotos();
        }:null);
        voiceCapture.show();
    }
    @Override public void onRequestPermissionsResult(int request,String[] permissions,int[] results){
        super.onRequestPermissionsResult(request,permissions,results);
        if(request==72&&results.length>0){
            if(results[0]==android.content.pm.PackageManager.PERMISSION_GRANTED)openSpeech();
            else status.setText("Microfoontoegang geweigerd.");
        }
    }
    @Override protected void onPause(){
        if(voiceCapture!=null){voiceCapture.close();voiceCapture=null;}
        super.onPause();
    }
    private void takePhoto(){
        if(!sameDevice()||busy||attachmentCount()>=2)return;
        if(!validId(selectedProject())){status.setText("Kies eerst een project.");return;}
        try{
            File folder=new File(getCacheDir(),"onsite-camera");
            if(!folder.isDirectory()&&!folder.mkdirs())throw new IOException("Camera cache unavailable");
            File[] old=folder.listFiles();
            if(old!=null)for(File file:old)if(file.getName().startsWith("capture-"))file.delete();
            cameraFile=File.createTempFile("capture-",".jpg",folder);
            cameraUri=FileProvider.getUriForFile(this,getPackageName()+".camera",cameraFile);
            Intent intent=new Intent(MediaStore.ACTION_IMAGE_CAPTURE);
            intent.putExtra(MediaStore.EXTRA_OUTPUT,cameraUri);
            intent.setClipData(ClipData.newRawUri("OnSite camera",cameraUri));
            intent.addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION|Intent.FLAG_GRANT_WRITE_URI_PERMISSION);
            startActivityForResult(intent,81);
        }catch(Exception e){deleteCamera();status.setText("Camera niet beschikbaar.");}
    }
    /** The system document picker grants access only to the explicitly selected URI. */
    private void chooseFile(boolean pdf){
        if(!sameDevice()||busy||attachmentCount()>=2||(pdf&&document!=null))return;
        String project=selectedProject();
        if(!validId(project)){status.setText("Kies eerst een project.");return;}
        try{
            pickerProject=project;
            Intent intent=new Intent(Intent.ACTION_OPEN_DOCUMENT);
            intent.addCategory(Intent.CATEGORY_OPENABLE);
            intent.setType(pdf?"application/pdf":"image/*");
            intent.addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION);
            startActivityForResult(intent,pdf?82:83);
        }catch(Exception e){pickerProject=null;status.setText("Bestandskiezer niet beschikbaar.");}
    }
    private void importChosenFile(boolean pdf,Uri uri,String project){
        if(uri==null||!ContentResolver.SCHEME_CONTENT.equals(uri.getScheme())||!sameDevice()||busy||
            !validId(project)||!project.equals(selectedProject())||attachmentCount()>=2||(pdf&&document!=null))return;
        busy=true;send.setEnabled(false);updateAttachmentControls();
        status.setText(pdf?"PDF voorbereiden…":"Foto voorbereiden…");
        io.execute(()->{
            try{
                byte[] bytes;
                try(InputStream input=getContentResolver().openInputStream(uri)){
                    bytes=ReportAttachments.read(input,pdf?ReportAttachments.MAX_PDF:ReportAttachments.MAX_IMAGE);
                }
                ReportAttachments.Pdf selected=null;byte[] image=null;
                if(pdf){
                    String name=null;
                    try(Cursor cursor=getContentResolver().query(uri,new String[]{OpenableColumns.DISPLAY_NAME},null,null,null)){
                        if(cursor!=null&&cursor.moveToFirst())name=cursor.getString(0);
                    }
                    selected=new ReportAttachments.Pdf(name,bytes);
                }else image=jpeg(bytes);
                ReportAttachments.Pdf selectedPdf=selected;byte[] selectedImage=image;
                runOnUiThread(()->{
                    if(!sameDevice())return;
                    busy=false;send.setEnabled(true);
                    if(project.equals(selectedProject())&&attachmentCount()<2){
                        if(pdf&&document==null)document=selectedPdf;
                        else if(!pdf)photos.add(selectedImage);
                        status.setText("Bijlage toegevoegd; nog niet verzonden.");
                    }else status.setText("Project of bijlagen gewijzigd. Kies het bestand opnieuw.");
                    showPhotos();refreshPending();
                });
            }catch(Exception e){runOnUiThread(()->{
                if(!sameDevice())return;
                busy=false;send.setEnabled(true);updateAttachmentControls();
                status.setText(pdf?"PDF niet bruikbaar of te groot (maximaal 3 MB).":"Foto niet bruikbaar of te groot.");
                refreshPending();
            });}
        });
    }
    @Override protected void onActivityResult(int request,int result,Intent data){
        super.onActivityResult(request,result,data);
        if(request==82||request==83){
            String project=pickerProject;pickerProject=null;
            if(result==RESULT_OK&&data!=null)importChosenFile(request==82,data.getData(),project);
            return;
        }
        if(request!=81)return;
        try{
            if(result==RESULT_OK&&sameDevice()&&!busy&&cameraFile!=null&&attachmentCount()<2){
                photos.add(jpeg(cameraFile));showPhotos();
            }
        }catch(Exception e){status.setText("Foto niet bruikbaar of te groot.");}
        finally{deleteCamera();}
    }
    private static byte[] jpeg(File file)throws Exception{
        try(InputStream input=new FileInputStream(file)){return jpeg(ReportAttachments.read(input,ReportAttachments.MAX_IMAGE));}
    }
    static byte[] jpeg(byte[] bytes)throws Exception{
        if(bytes.length<1||bytes.length>ReportAttachments.MAX_IMAGE)throw new IOException("Invalid image file");
        BitmapFactory.Options opts=new BitmapFactory.Options();opts.inJustDecodeBounds=true;BitmapFactory.decodeByteArray(bytes,0,bytes.length,opts);
        if(opts.outWidth<1||opts.outHeight<1||Math.max(opts.outWidth,opts.outHeight)>20000)throw new IOException("Invalid image");
        int sample=1;while(Math.max(opts.outWidth,opts.outHeight)/sample>3200)sample*=2;
        opts.inSampleSize=sample;opts.inJustDecodeBounds=false;
        Bitmap image=BitmapFactory.decodeByteArray(bytes,0,bytes.length,opts);
        if(image==null)throw new IOException("Invalid image");
        Bitmap scaled=null;
        try{
            // Camera orientation is in EXIF. Correct it before the metadata-free re-encode.
            int orientation=android.media.ExifInterface.ORIENTATION_NORMAL;
            try{
                android.media.ExifInterface exif=new android.media.ExifInterface(new ByteArrayInputStream(bytes));
                orientation=exif.getAttributeInt(android.media.ExifInterface.TAG_ORIENTATION,orientation);
            }catch(IOException ignored){/* A decoded image need not contain readable EXIF. */}
            Matrix matrix=new Matrix();
            switch(orientation){
                case 2:matrix.setScale(-1,1);break;
                case 3:matrix.setRotate(180);break;
                case 4:matrix.setScale(1,-1);break;
                case 5:matrix.setRotate(90);matrix.postScale(-1,1);break;
                case 6:matrix.setRotate(90);break;
                case 7:matrix.setRotate(-90);matrix.postScale(-1,1);break;
                case 8:matrix.setRotate(-90);break;
            }
            float ratio=Math.min(1f,1600f/Math.max(image.getWidth(),image.getHeight()));
            matrix.postScale(ratio,ratio);
            scaled=Bitmap.createBitmap(image,0,0,image.getWidth(),image.getHeight(),matrix,true);
            for(int quality:new int[]{85,65,45,25}){
                ByteArrayOutputStream out=new ByteArrayOutputStream();
                if(scaled.compress(Bitmap.CompressFormat.JPEG,quality,out)&&out.size()<=1_500_000)return out.toByteArray();
            }
            throw new IOException("Photo too large");
        }finally{if(scaled!=null&&scaled!=image)scaled.recycle();image.recycle();}
    }
    private void showPhotos(){
        photoRows.removeAllViews();
        for(int i=0;i<photos.size();i++){
            final int index=i;
            label(photoRows,"Foto "+(i+1)+" · "+(photos.get(i).length/1024)+" KB",14);
            button(photoRows,"Verwijder foto "+(i+1),()->{if(!busy){photos.remove(index);showPhotos();}});
        }
        if(document!=null){
            label(photoRows,document.filename,14);
            button(photoRows,"Verwijder PDF",()->{if(!busy){document=null;showPhotos();}});
        }
        if(voiceAttachment!=null){
            label(photoRows,"Spraakopname · "+((voiceAttachment.length-44)/32000)+" s",14);
            button(photoRows,"Verwijder spraakopname",()->{if(!busy){voiceAttachment=null;showPhotos();}});
            label(photoRows,"De opname wordt pas bij Verzenden privé opgeslagen in het projectdossier.",13);
        }
        updateAttachmentControls();
    }
    private void updateAttachmentControls(){
        boolean available=!busy&&attachmentCount()<2;
        cameraButton.setEnabled(available);galleryButton.setEnabled(available);
        pdfButton.setEnabled(available&&document==null);
    }
    private void deleteCamera(){
        if(cameraUri!=null){revokeUriPermission(cameraUri,Intent.FLAG_GRANT_READ_URI_PERMISSION|Intent.FLAG_GRANT_WRITE_URI_PERMISSION);cameraUri=null;}
        if(cameraFile!=null){cameraFile.delete();cameraFile=null;}
    }
    @Override protected void onResume(){super.onResume();if(root!=null){if(!sameDevice()){finish();return;}refreshPending();}}
    @Override protected void onDestroy(){destroyed=true;deleteCamera();photos.clear();document=null;voiceAttachment=null;pickerProject=null;io.shutdown();super.onDestroy();}
}
