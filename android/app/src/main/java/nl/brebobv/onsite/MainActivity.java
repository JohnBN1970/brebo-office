package nl.brebobv.onsite;

import android.Manifest;
import android.app.*;
import android.os.*;
import android.content.*;
import android.content.pm.PackageManager;
import android.graphics.Color;
import android.net.Uri;
import android.provider.Settings;
import android.text.InputType;
import android.view.*;
import android.widget.*;
import org.json.*;
import java.util.concurrent.Executors;

public final class MainActivity extends Activity {
    private LinearLayout root;
    private VoiceCaptureDialog voiceCapture;
    private void openVoiceCapture() {
        if (!linked()) return;
        if (checkSelfPermission(Manifest.permission.RECORD_AUDIO) != PackageManager.PERMISSION_GRANTED) {
            requestPermissions(new String[]{Manifest.permission.RECORD_AUDIO}, 71);
            return;
        }
        if (voiceCapture != null) voiceCapture.close();
        voiceCapture = new VoiceCaptureDialog(this);
        voiceCapture.show();
    }
    private TextView status;
    private boolean busy;
    private String pendingToken;
    private String displayedBootstrap;
    private String displayedActivity;
    private int selectedTab=0;
    private java.time.LocalDate registrationDay=java.time.LocalDate.now();
    private static final String[] TABS={"Vandaag","Projecten","Registraties","Mijn profiel"};
    private static final int INK=0xff102b2a, MUTED=0xff526663, GREEN=0xff185e4c;
    private final java.util.concurrent.ExecutorService io=Executors.newSingleThreadExecutor();
    private final Handler handler=new Handler(Looper.getMainLooper());
    private final Runnable tick=new Runnable(){ public void run(){ updateStatus();handler.postDelayed(this,3000); }};

    public void onCreate(Bundle state) {
        super.onCreate(state);
        if(state!=null){
            pendingToken=state.getString("pending_token");
            selectedTab=Math.max(0,Math.min(TABS.length-1,state.getInt("workspace_tab",0)));
            try{registrationDay=java.time.LocalDate.parse(state.getString("registration_day",""));}catch(Exception ignored){}
        }
        boolean start=readLink(getIntent()); render();
        if(start)activatePersonalLink();
    }
    public void onSaveInstanceState(Bundle out) {
        super.onSaveInstanceState(out);out.putString("pending_token",pendingToken);
        out.putInt("workspace_tab",selectedTab);out.putString("registration_day",registrationDay.toString());
    }
    protected void onNewIntent(Intent i) { super.onNewIntent(i);setIntent(i);boolean start=readLink(i);render();if(start)activatePersonalLink(); }
    private boolean readLink(Intent i) {
        boolean start=false;
        Uri u=i.getData();
        if(u!=null && "brebo-onsite".equals(u.getScheme()) && "activate".equals(u.getHost())) {
            String token=u.getQueryParameter("token");
            if(token!=null && token.matches("[A-Za-z0-9_-]{32,128}")) {
                pendingToken=token;
                // A valid personal Office link activates immediately on Android, as on iOS.
                start=true;
            }
        }
        i.setData(null);
        return start;
    }
    private void activatePersonalLink() {
        if(busy)return;
        if(linked()) {
            pendingToken=null;
            message("Dit toestel is al gekoppeld. Ontkoppel het eerst als je een andere medewerker wilt activeren.");
            return;
        }
        if(pendingToken!=null)activate(pendingToken);
    }
    protected void onResume() {
        super.onResume();
        if(!Zones.allowed(this))Zones.stop(this);
        if(linked())SyncWorker.schedule(this);
        handler.post(tick); render();
    }
    protected void onPause() { if(voiceCapture!=null){voiceCapture.close();voiceCapture=null;}super.onPause();handler.removeCallbacks(tick); }
    protected void onDestroy() { if(activeMessage!=null)activeMessage.dismiss(); super.onDestroy();io.shutdown(); }
    private int dp(int v) { return Math.round(v*getResources().getDisplayMetrics().density); }
    private TextView text(String value,int size,int color) {
        TextView t=new TextView(this);t.setText(value);t.setTextSize(size);t.setTextColor(color);t.setPadding(0,dp(6),0,dp(6));root.addView(t);return t;
    }
    private void button(String label,Runnable action) {
        Button b=new Button(this);b.setText(label);b.setAllCaps(false);b.setTextColor(Color.WHITE);
        b.setBackgroundTintList(android.content.res.ColorStateList.valueOf(Color.rgb(24,94,76)));
        LinearLayout.LayoutParams p=new LinearLayout.LayoutParams(-1,dp(54));p.topMargin=dp(12);root.addView(b,p);
        b.setEnabled(!busy);b.setOnClickListener(v->action.run());
    }
    private void captureButton(LinearLayout row,int icon,String label,Runnable action){
        ImageButton button=new ImageButton(this);
        button.setImageResource(icon);
        button.setContentDescription(label);
        button.setEnabled(!busy);
        button.setOnClickListener(v->action.run());
        row.addView(button,new LinearLayout.LayoutParams(0,dp(54),1));
    }
    private boolean linked() {
        try { return new Vault(this).token()!=null; }catch(Exception e) { return false; }
    }
    private void render() {
        displayedBootstrap=Zones.prefs(this).getString("bootstrap","");
        displayedActivity=null;
        boolean active=linked();
        if(!active)selectedTab=0;
        LinearLayout shell=new LinearLayout(this);shell.setOrientation(LinearLayout.VERTICAL);
        shell.setBackgroundColor(Color.rgb(245,247,244));
        ScrollView scroll=new ScrollView(this);scroll.setFillViewport(true);
        root=new LinearLayout(this);root.setOrientation(LinearLayout.VERTICAL);root.setPadding(dp(24),dp(24),dp(24),dp(28));
        // Keep the welcome screen visible without automatically opening the keyboard.
        root.setFocusableInTouchMode(true);
        scroll.addView(root);
        root.requestFocus();
        shell.setOnApplyWindowInsetsListener((v,insets)->{
            if(Build.VERSION.SDK_INT>=30) {
                android.graphics.Insets bars=insets.getInsets(WindowInsets.Type.systemBars()|WindowInsets.Type.ime());
                v.setPadding(bars.left,bars.top,bars.right,bars.bottom);
            } else v.setPadding(insets.getSystemWindowInsetLeft(),insets.getSystemWindowInsetTop(),insets.getSystemWindowInsetRight(),insets.getSystemWindowInsetBottom());
            return insets;
        });
        shell.addView(scroll,new LinearLayout.LayoutParams(-1,0,1f));
        if(active)addTabs(shell);
        setContentView(shell);
        text("BREBO  /  OP LOCATIE",12,Color.rgb(38,102,82));
        TextView title=text("OnSite",38,Color.rgb(16,43,42));title.setTypeface(null,android.graphics.Typeface.BOLD);
        text("Android · "+BuildConfig.VERSION_NAME,13,MUTED);
        status=text("",15,Color.rgb(16,43,42));
        if(!linked()) {
            text("Welkom op de bouwplaats",24,Color.rgb(16,43,42));
            text("Koppel dit toestel met de persoonlijke activatielink die je via Office hebt ontvangen.",16,Color.DKGRAY);
            EditText field=new EditText(this);field.setHint("Activatiecode of volledige link");
            field.setSingleLine(true);field.setInputType(InputType.TYPE_CLASS_TEXT|InputType.TYPE_TEXT_VARIATION_PASSWORD);
            if(pendingToken!=null)field.setText(pendingToken);
            root.addView(field,new LinearLayout.LayoutParams(-1,dp(60)));
            button("Toestel koppelen",()->{
                String token=field.getText().toString().trim();
                if(token.startsWith("brebo-onsite://")) {
                    Uri u=Uri.parse(token);
                    if(!"activate".equals(u.getHost())) { message("Ongeldige activatielink.");return; }
                    token=u.getQueryParameter("token");
                }
                if(token==null || !token.matches("[A-Za-z0-9_-]{32,128}")) {message("Vul de activatiecode uit je persoonlijke link in.");return;}
                activate(token);
            });
        } else {
            JSONObject bootstrap=null;
            try{bootstrap=new JSONObject(displayedBootstrap);}catch(JSONException ignored){}
            JSONObject employee=bootstrap==null?null:bootstrap.optJSONObject("employee");
            JSONArray assigned=bootstrap==null?null:bootstrap.optJSONArray("projects");
            if(assigned==null)assigned=new JSONArray();
            switch(selectedTab){
                case 1 -> renderProjects(assigned);
                case 2 -> renderRegistrations(assigned);
                case 3 -> renderProfile(employee);
                default -> renderToday(employee,assigned);
            }
        }
        text("Locatiemeldingen kunnen vertraagd aankomen. Controleer je aanwezigheid bij twijfel met de uitvoerder.",13,Color.DKGRAY);
        updateStatus();
    }
    private void addTabs(LinearLayout shell){
        LinearLayout nav=new LinearLayout(this);nav.setOrientation(LinearLayout.HORIZONTAL);
        nav.setBackgroundColor(Color.WHITE);
        for(int i=0;i<TABS.length;i++){
            int tab=i;Button item=new Button(this);
            item.setText(TABS[i]);item.setTextSize(12);item.setAllCaps(false);
            item.setTag("onsite.tab."+i);item.setSelected(i==selectedTab);item.setEnabled(!busy);
            item.setTextColor(i==selectedTab?Color.WHITE:INK);
            item.setBackgroundTintList(android.content.res.ColorStateList.valueOf(i==selectedTab?GREEN:0xffe6ece9));
            item.setPadding(dp(2),dp(4),dp(2),dp(4));
            nav.addView(item,new LinearLayout.LayoutParams(0,-2,1f));
            item.setOnClickListener(v->{selectedTab=tab;render();});
        }
        shell.addView(nav,new LinearLayout.LayoutParams(-1,-2));
    }
    private void heading(String value){TextView t=text(value,24,INK);t.setTypeface(null,android.graphics.Typeface.BOLD);}
    private static String name(JSONObject project){
        String id=project.optString("id","");
        return project.optString("name","").trim().isEmpty()?"Project "+id:project.optString("name");
    }
    private String projectName(JSONArray assigned,String id){
        for(int i=0;i<assigned.length();i++){
            JSONObject p=assigned.optJSONObject(i);
            if(p!=null&&id.equals(p.optString("id")))return name(p);
        }
        return "Project "+id;
    }
    private void projectRows(JSONArray assigned){
        if(assigned.length()==0)text("Geen projecten toegewezen.",16,MUTED);
        for(int i=0;i<assigned.length();i++){
            JSONObject p=assigned.optJSONObject(i);
            if(p==null)continue;
            String id=p.optString("id","");
            JSONArray zones=p.optJSONArray("zones");
            int count=zones==null?0:zones.length();
            button(name(p),()->showProject(p));
            text(count==0?"Nog geen projectzone ingesteld":count+" projectzone(s)",13,MUTED);
        }
    }
    private void showProject(JSONObject p){
        if(!linked())return;
        String id=p.optString("id","");
        JSONArray zones=p.optJSONArray("zones");
        StringBuilder details=new StringBuilder("Toegewezen vanuit CompanyControl");
        if(zones==null||zones.length()==0)details.append("\nNog geen projectzone ingesteld.");
        else for(int i=0;i<zones.length();i++){
            JSONObject z=zones.optJSONObject(i);
            if(z!=null)details.append("\n").append(z.optString("name","Projectzone"));
        }
        AlertDialog.Builder dialog=new AlertDialog.Builder(this).setTitle(name(p)).setMessage(details.toString()).setNegativeButton("Terug",null);
        if(Api.isCurrentOfficeTest()&&id.matches("[1-9][0-9]{0,18}")){
            dialog.setPositiveButton("Foto maken", (d,w)->openReport(id,false,true));
            dialog.setNeutralButton("Inspreken",(d,w)->openReport(id,true));
        }
        dialog.show();
    }
    private void openReport(String project,boolean voice){
        openReport(project,voice,false);
    }
    private void openReport(String project,boolean voice,boolean camera){
        if(!linked()||!Api.isCurrentOfficeTest())return;
        Intent intent=new Intent(this,ProjectReportsActivity.class);
        if(camera)intent.putExtra("start_with_camera",true);
        if(project!=null)intent.putExtra("selected_project_id",project);
        if(voice)intent.putExtra("start_with_voice",true);
        startActivity(intent);
    }
    private void renderToday(JSONObject employee,JSONArray assigned){
        heading("Vandaag");
        text(employee==null?"Je toestel is gekoppeld":"Hallo, "+employee.optString("display_name",""),21,INK);
        text(java.time.LocalDate.now().format(java.time.format.DateTimeFormatter.ofPattern("EEEE d MMMM",java.util.Locale.forLanguageTag("nl-NL"))),15,MUTED);
        java.util.List<JSONObject> recognized = new java.util.ArrayList<>();
        text("AANWEZIGHEID",13,GREEN);
        if(!Zones.allowed(this)){
            text("Automatische aanwezigheid uit",17,INK);
            button("Automatische aanwezigheid instellen",this::enable);
        }else{
            java.util.Set<String> inside=java.util.Collections.emptySet();
            boolean fresh=Zones.prefs(this).getBoolean("registered",false)&&System.currentTimeMillis()-Zones.prefs(this).getLong("registered_at",0)<Zones.TTL;
            try(LocalStore store=new LocalStore(this)){if(fresh)inside=store.insideZones();}
            boolean shown=false;
            for(int i=0;i<assigned.length();i++){
                JSONObject p=assigned.optJSONObject(i);if(p==null)continue;
                JSONArray zones=p.optJSONArray("zones");if(zones==null)continue;
                for(int j=0;j<zones.length();j++){
                    JSONObject z=zones.optJSONObject(j);
                    if(z!=null&&inside.contains(p.optString("id")+":"+z.optString("id"))){
                        recognized.add(p);
                        text("Aanwezig op "+name(p),18,GREEN);shown=true;break;
                    }
                }
            }
            if(!shown)text(assigned.length()==0?"Geen project toegewezen":"Geen actuele aankomst bevestigd",16,MUTED);
            text("Binnenkomst en vertrek worden automatisch herkend bij toegewezen zones.",14,MUTED);
        }
        text("MIJN WERK",13,GREEN);
        if(Api.isCurrentOfficeTest()){
            button("Ontvangen berichten",()->startActivity(new Intent(this,WorkPackagesActivity.class).putExtra("office_mailbox",true)));
            button("Mijn werkpakketten",()->startActivity(new Intent(this,WorkPackagesActivity.class)));
            if(assigned.length()>0){
                LinearLayout actions=new LinearLayout(this);
                root.addView(actions);
                captureButton(actions,android.R.drawable.ic_btn_speak_now,"Werk inspreken",()->captureProject(assigned,recognized,true));
                captureButton(actions,android.R.drawable.ic_menu_camera,"Foto maken",()->captureProject(assigned,recognized,false));
            }
        }else button("Inspreken (lokale opname)",this::openVoiceCapture);
        text("MIJN PROJECTEN",13,GREEN);projectRows(assigned);
        text("LAATSTE REGISTRATIE",13,GREEN);
        try(LocalStore store=new LocalStore(this)){
            java.util.List<LocalStore.Registration> rows=store.history(java.time.Instant.now());
            if(rows.isEmpty())text("Nog geen bewaarde IN/UIT-registraties.",15,MUTED);
            else{registrationRow(rows.get(0),assigned);button("Bekijk registraties",()->{selectedTab=2;render();});}
        }catch(Exception e){text("Registraties tijdelijk niet leesbaar.",15,MUTED);}
    }
    private void captureProject(JSONArray assigned,java.util.List<JSONObject> recognized,boolean voice){
        if(recognized.size()==1){
            openReport(recognized.get(0).optString("id"),voice,!voice);
            return;
        }
        java.util.List<JSONObject> choices=new java.util.ArrayList<>();
        java.util.List<String> names=new java.util.ArrayList<>();
        for(int i=0;i<assigned.length();i++){
            JSONObject project=assigned.optJSONObject(i);
            if(project!=null){ choices.add(project); names.add(name(project)); }
        }
        new AlertDialog.Builder(this).setTitle("Kies project").setItems(names.toArray(new String[0]),
            (dialog,index)->openReport(choices.get(index).optString("id"),voice,!voice)).show();
    }
    private void renderProjects(JSONArray assigned){
        heading("Projecten");text("Toegewezen vanuit Office",15,MUTED);projectRows(assigned);
    }
    private void registrationRow(LocalStore.Registration row,JSONArray assigned){
        String time=row.time().atZone(java.time.ZoneId.systemDefault()).format(java.time.format.DateTimeFormatter.ofPattern("HH:mm:ss"));
        text(("in".equals(row.kind())?"IN":"UIT")+" · "+time+" · "+projectName(assigned,row.project()),17,INK);
        text("Zone "+row.zone()+" · "+row.status(),13,MUTED);
    }
    private void renderRegistrations(JSONArray assigned){
        heading("Registraties");
        button("Datum: "+registrationDay.format(java.time.format.DateTimeFormatter.ofPattern("dd-MM-yyyy")),()->{
            new DatePickerDialog(this,(view,y,m,d)->{registrationDay=java.time.LocalDate.of(y,m+1,d);render();},
                registrationDay.getYear(),registrationDay.getMonthValue()-1,registrationDay.getDayOfMonth()).show();
        });
        text("IN/UIT blijft na verzending en herstart zichtbaar. Goedgekeurde registraties verdwijnen pas na 5 dagen uit deze weergave. Aanwezigheid is geen goedgekeurde werktijd.",14,MUTED);
        try(LocalStore store=new LocalStore(this)){
            java.util.List<LocalStore.Registration> rows=store.history(java.time.Instant.now());boolean found=false;
            for(LocalStore.Registration row:rows)if(row.time().atZone(java.time.ZoneId.systemDefault()).toLocalDate().equals(registrationDay)){
                registrationRow(row,assigned);found=true;
            }
            if(!found){
                text("Geen registraties voor deze dag.",16,MUTED);
                if(!rows.isEmpty())button("Toon laatste registratiedag",()->{registrationDay=rows.get(0).time().atZone(java.time.ZoneId.systemDefault()).toLocalDate();render();});
            }
        }catch(Exception e){text("Registraties tijdelijk niet leesbaar.",15,MUTED);}
        button("Vernieuw registraties",this::render);
    }
    private void renderProfile(JSONObject employee){
        heading("Mijn profiel");
        text("Medewerker",13,GREEN);
        text(employee==null?"Naam nog niet opgehaald":employee.optString("display_name",""),21,INK);
        String tag=employee==null?"":employee.optString("language","");
        text("Voorkeurstaal vanuit Office",13,GREEN);
        text(tag.trim().isEmpty()?"Nog niet opgehaald":java.util.Locale.forLanguageTag(tag).getDisplayName(java.util.Locale.forLanguageTag("nl-NL")),17,INK);
        text("Laat de voorkeurstaal zo nodig in CompanyControl aanpassen. Gesproken taal wordt afzonderlijk herkend.",14,MUTED);
        text("LOCATIETOEGANG",13,GREEN);
        text(Zones.allowed(this)?"Automatische aanwezigheid toegestaan":"Locatietoestemming of activering ontbreekt",15,INK);
        button(Zones.allowed(this)?"Locatie-instellingen openen":"Automatische aanwezigheid instellen",()->{if(Zones.allowed(this))settings();else enable();});
        if(Zones.prefs(this).getBoolean("consent",false))
            button("Automatische aanwezigheid pauzeren",()->{
                Zones.prefs(this).edit().putBoolean("consent",false).commit();Zones.stop(this);render();
            });
        text("APPSTATUS",13,GREEN);
        text("Gekoppeld aan Office · "+BuildConfig.VERSION_NAME,16,INK);
        if(Api.isCurrentOfficeTest())text("Omgeving: Office-test",14,MUTED);
        button("Projecten en meldingen synchroniseren",()->{SyncWorker.schedule(this);message("Synchronisatie aangevraagd.");});
        button("Toestel ontkoppelen",()->new AlertDialog.Builder(this).setTitle("Toestel ontkoppelen?")
            .setMessage("Locatiebewaking stopt. Niet-verstuurde meldingen en lokale historie worden van dit toestel verwijderd. Synchroniseer eerst als je deze wilt bewaren.")
            .setNegativeButton("Terug",null).setPositiveButton("Ontkoppelen",(d,w)->{
                busy=true;
                io.execute(()->{
                    synchronized(SyncWorker.LOCK){
                        Zones.prefs(this).edit().clear().commit();Zones.stop(this);new Vault(this).clear();
                        try(LocalStore store=new LocalStore(this)){store.clear();}
                        androidx.work.WorkManager.getInstance(this).cancelUniqueWork("onsite-refresh");
                    }
                    runOnUiThread(()->{busy=false;render();});
                });
            }).show());
    }
    private void activate(String token) {
        if(busy || linked())return;
        try(LocalStore store=new LocalStore(this)) {
            if(store.count()>0) {
                new AlertDialog.Builder(this).setTitle("Meldingen van de vorige koppeling")
                    .setMessage("Er staan nog meldingen van een vorige toestelkoppeling op dit toestel. Bij opnieuw koppelen worden deze verwijderd. Stem dit zo nodig eerst af met de uitvoerder.")
                    .setNegativeButton("Terug",null).setPositiveButton("Verwijderen en koppelen",(d,w)->{
                        synchronized(SyncWorker.LOCK) {
                            try(LocalStore old=new LocalStore(this)){old.clear();}
                            Zones.prefs(this).edit().clear().commit();
                        }
                        activate(token);
                    }).show();
                return;
            }
        }
        busy=true;render();
        io.execute(()->{
            String error=null;
            try {
                synchronized(SyncWorker.LOCK) {
                    // A recreated Activity can finish activation while this one is waiting.
                    if(new Vault(this).token()==null) {
                    JSONObject result=new Api().call("activate",null,new JSONObject().put("activation_token",token));
                    Zones.prefs(this).edit().clear().commit();
                    new Vault(this).save(result.getString("device_token"));
                    pendingToken=null;
                    SyncWorker.schedule(this);
                    }
                }
            }catch(Exception e){error=e instanceof Api.Failure?"Activatie door Office geweigerd (HTTP "+((Api.Failure)e).status+"). "+(((Api.Failure)e).status==401?"De link is verlopen of al gebruikt. Vraag een nieuwe persoonlijke link aan.":((Api.Failure)e).status==403?"Controleer de Office-testtoegang.":((Api.Failure)e).status==503?"De activatieservice is tijdelijk niet beschikbaar.":"Probeer later opnieuw of meld deze foutcode."):"Geen verbinding met Office of fout bij het verwerken van de activatie. Probeer opnieuw.";}
            String message=error;
            runOnUiThread(()->{busy=false;render();if(message!=null)message(message);});
        });
    }
    private void enable() {
        if(!Zones.locationEnabled(this)) {
            new AlertDialog.Builder(this).setTitle("Telefoonlocatie staat uit")
                .setMessage("Schakel eerst de locatie van je telefoon in en keer daarna terug naar OnSite.")
                .setPositiveButton("Locatie inschakelen",(d,w)->startActivity(new Intent(Settings.ACTION_LOCATION_SOURCE_SETTINGS)))
                .setNegativeButton("Later",null).show();return;
        }
        new AlertDialog.Builder(this).setTitle("Aanwezigheid automatisch herkennen")
            .setMessage("OnSite gebruikt je locatie ook wanneer de app gesloten is om aankomst en vertrek bij je projectzones te herkennen. Er wordt geen routehistorie naar Office verstuurd. Je kunt dit op ieder moment pauzeren.\n\nKies nauwkeurige locatie en daarna ‘Altijd toestaan’ bij de Android-locatie-instellingen.")
            .setNegativeButton("Nu niet",null).setPositiveButton("Instellen",(d,w)->{
                Zones.prefs(this).edit().putBoolean("consent",true).commit();
                if(checkSelfPermission(Manifest.permission.ACCESS_FINE_LOCATION)!=PackageManager.PERMISSION_GRANTED)
                    requestPermissions(new String[]{Manifest.permission.ACCESS_FINE_LOCATION,Manifest.permission.ACCESS_COARSE_LOCATION},31);
                else background();
            }).show();
    }
    private void background() {
        if(Build.VERSION.SDK_INT==29 && checkSelfPermission(Manifest.permission.ACCESS_BACKGROUND_LOCATION)!=PackageManager.PERMISSION_GRANTED)
            requestPermissions(new String[]{Manifest.permission.ACCESS_BACKGROUND_LOCATION},32);
        else if(Build.VERSION.SDK_INT>=30 && checkSelfPermission(Manifest.permission.ACCESS_BACKGROUND_LOCATION)!=PackageManager.PERMISSION_GRANTED)
            settings();
        else { SyncWorker.schedule(this);render(); }
    }
    private void settings() {
        startActivity(new Intent(Settings.ACTION_APPLICATION_DETAILS_SETTINGS,Uri.parse("package:"+getPackageName())));
    }
    public void onRequestPermissionsResult(int request,String[] p,int[] results) {
        super.onRequestPermissionsResult(request,p,results);
        if(request==31 && checkSelfPermission(Manifest.permission.ACCESS_FINE_LOCATION)==PackageManager.PERMISSION_GRANTED)
            new AlertDialog.Builder(this).setTitle("Ook op de achtergrond")
                .setMessage("Open de app-instellingen, kies Machtigingen → Locatie → Altijd toestaan.")
                .setPositiveButton("Doorgaan",(d,w)->background()).setNegativeButton("Later",null).show();
        if(request==32)SyncWorker.schedule(this);
        if(request==71 && results.length>0) {
            if(results[0]==PackageManager.PERMISSION_GRANTED) openVoiceCapture();
            else message("Microfoontoegang geweigerd.");
        }
        render();
    }
    private void updateStatus() {
        if(status==null)return;
        if(!java.util.Objects.equals(displayedBootstrap,Zones.prefs(this).getString("bootstrap",""))) {render();return;}
        boolean registered=Zones.allowed(this)&&Zones.prefs(this).getBoolean("registered",false)
            && System.currentTimeMillis()-Zones.prefs(this).getLong("registered_at",0)<Zones.TTL;
        String label=!linked()?"Nog niet gekoppeld":registered?"● Automatische aanwezigheid actief":"○ Automatische aanwezigheid niet actief";
        try(LocalStore store=new LocalStore(this)) {
            int n=store.count(), rejected=store.rejected();
            String revision=linked()?registered+":"+n+":"+rejected+":"+store.historyRevision():"";
            if(displayedActivity!=null&&!displayedActivity.equals(revision)){render();return;}
            displayedActivity=revision;
            if(n>0)label+="\n"+n+" melding(en) op dit toestel"+(rejected>0?" · "+rejected+" door Office geweigerd":" · wachten op verzending");
        }
        String error=Zones.prefs(this).getString("error","");
        if(!error.trim().isEmpty())label+="\n"+error;
        status.setText(label);
    }
    private AlertDialog activeMessage;
    AlertDialog currentMessage() { return activeMessage; }
    private void message(String s) {
        if(isFinishing()||isDestroyed())return;
        if(activeMessage!=null)activeMessage.dismiss();
        activeMessage=new AlertDialog.Builder(this).setMessage(s).setPositiveButton("OK",null).show();
    }
}
