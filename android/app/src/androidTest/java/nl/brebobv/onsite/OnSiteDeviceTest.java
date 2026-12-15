package nl.brebobv.onsite;

import android.content.*;
import android.net.Uri;
import android.widget.EditText;
import androidx.test.core.app.ActivityScenario;
import androidx.test.ext.junit.runners.AndroidJUnit4;
import androidx.test.platform.app.InstrumentationRegistry;
import androidx.test.uiautomator.*;
import androidx.work.WorkManager;
import org.json.JSONObject;
import org.junit.*;
import org.junit.runner.RunWith;
import java.util.concurrent.TimeUnit;
import static org.junit.Assert.*;

@RunWith(AndroidJUnit4.class)
public class OnSiteDeviceTest {
    private Context context;
    private UiDevice device;
    private final Contract.Zone zone = new Contract.Zone("123:7","123","7","Testzone",51.36,4.47,100);

    @Before public void prepare() throws Exception {
        context=InstrumentationRegistry.getInstrumentation().getTargetContext();
        device=UiDevice.getInstance(InstrumentationRegistry.getInstrumentation());
        // Emulator tests must never contact the live Office environment.
        assertEquals("https://127.0.0.1:1",BuildConfig.API_BASE_URL);
        clean();
        device.wakeUp();
        device.executeShellCommand("wm dismiss-keyguard");
        device.waitForIdle(10000);
    }
    @After public void finish() throws Exception { clean(); }
    private void clean() throws Exception {
        WorkManager.getInstance(context).cancelAllWork().getResult().get(10,TimeUnit.SECONDS);
        new Vault(context).clear();
        Zones.prefs(context).edit().clear().commit();
        try(LocalStore store=new LocalStore(context)){store.clear();}
    }
    @Test public void welcomeScreenStartsAndCanBeCaptured() throws Exception {
        try(ActivityScenario<MainActivity> activity=ActivityScenario.launch(MainActivity.class)) {
            activity.onActivity(a->{
                assertNotNull(findText(a.findViewById(android.R.id.content),"Welkom op de bouwplaats"));
                assertTrue(findText(a.findViewById(android.R.id.content),"Toestel koppelen") instanceof android.widget.Button);
            });
            assertNull(new Vault(context).token());
            // The test runner uninstalls the app afterwards, so retain the capture outside app storage.
            device.executeShellCommand("screencap -p /sdcard/Download/onsite-welcome.png");
            assertTrue(device.executeShellCommand("ls /sdcard/Download/onsite-welcome.png").contains("onsite-welcome.png"));
        }
    }
    @Test public void invalidActivationIsExplainedWithoutLinking() throws Exception {
        try(ActivityScenario<MainActivity> activity=ActivityScenario.launch(MainActivity.class)) {
            activity.onActivity(a->{
                android.view.View button=findText(a.findViewById(android.R.id.content),"Toestel koppelen");
                assertNotNull("Activation button must be present",button);
                assertTrue(button.performClick());
            });
            assertMessage(activity,"Vul de activatiecode uit je persoonlijke link in.");
            assertNull(new Vault(context).token());
            dismissMessage(activity);
        }
    }
    @Test public void personalActivationLinkIsClearedFromIntentAndSurvivesFailedRequestAndRecreation() throws Exception {
        String token="emulator-token-for-confirmation-only";
        Intent link=new Intent(context,MainActivity.class)
            .setAction(Intent.ACTION_VIEW).setData(Uri.parse("brebo-onsite://activate?token="+token));
        try(ActivityScenario<MainActivity> activity=ActivityScenario.launch(MainActivity.class)) {
            activity.onActivity(a->{
                Intent launchMetadata=new Intent(a.getIntent());
                a.onNewIntent(link);
                assertEquals(token,findInput(a.findViewById(android.R.id.content)).getText().toString());
                assertNull(a.getIntent().getData());
                // ActivityScenario filters lifecycle events by the original launch Intent.
                // Restore only its routing metadata; the app's saved pending token is unchanged.
                a.setIntent(launchMetadata);
            });
            assertMessage(activity,"Geen verbinding met Office of fout bij het verwerken van de activatie. Probeer opnieuw.");
            dismissMessage(activity);
            activity.recreate();
            activity.onActivity(a->{
                android.view.ViewGroup content=a.findViewById(android.R.id.content);
                assertEquals(token,findInput(content).getText().toString());
            });
            assertNull(new Vault(context).token());
        }
    }
    // Inspect the actual activity/dialog hierarchy on the UI thread rather
    // than another system window that may temporarily obscure the emulator.
    private android.view.View findText(android.view.View view,String text) {
        if(view instanceof android.widget.TextView && text.contentEquals(((android.widget.TextView)view).getText()))return view;
        if(view instanceof android.view.ViewGroup) {
            android.view.ViewGroup group=(android.view.ViewGroup)view;
            for(int i=0;i<group.getChildCount();i++){android.view.View found=findText(group.getChildAt(i),text);if(found!=null)return found;}
        }
        return null;
    }
    private void assertMessage(ActivityScenario<MainActivity> activity,String expected) {
        long until=android.os.SystemClock.elapsedRealtime()+35000;
        while(android.os.SystemClock.elapsedRealtime()<until) {
            boolean[] found={false};
            activity.onActivity(a->{
                android.app.AlertDialog dialog=a.currentMessage();
                if(dialog!=null&&dialog.isShowing()){
                    android.widget.TextView body=dialog.findViewById(android.R.id.message);
                    found[0]=body!=null&&expected.contentEquals(body.getText());
                }
            });
            if(found[0])return;
            android.os.SystemClock.sleep(200);
        }
        fail("Expected actual activity dialog: "+expected);
    }
    private void dismissMessage(ActivityScenario<MainActivity> activity) {
        activity.onActivity(a->{assertNotNull(a.currentMessage());a.currentMessage().dismiss();});
    }
    private EditText findInput(android.view.View v) {
        if(v instanceof EditText)return (EditText)v;
        if(v instanceof android.view.ViewGroup) {
            android.view.ViewGroup group=(android.view.ViewGroup)v;
            for(int i=0;i<group.getChildCount();i++){EditText input=findInput(group.getChildAt(i));if(input!=null)return input;}
        }
        return null;
    }
    @Test public void explicitPersonalLinkStartsActivationWithoutTypingCode() throws Exception {
        String token="emulator-only-auto-activation-token";
        Intent link=new Intent(context,MainActivity.class).setAction(Intent.ACTION_VIEW)
            .setData(Uri.parse("brebo-onsite://activate?token="+token));
        try(ActivityScenario<MainActivity> activity=ActivityScenario.launch(MainActivity.class)) {
            activity.onActivity(a->{
                Intent routing=new Intent(a.getIntent());
                a.onNewIntent(link);
                a.setIntent(routing);
            });
            // The deliberately unreachable emulator API proves the activation was attempted.
            assertMessage(activity,"Geen verbinding met Office of fout bij het verwerken van de activatie. Probeer opnieuw.");
            assertNull(new Vault(context).token());
            dismissMessage(activity);
        }
    }
    @Test public void personalLinkCannotSilentlyReplaceLinkedEmployee() throws Exception {
        new Vault(context).save("existing-emulator-device-token");
        Intent link=new Intent(context,MainActivity.class).setAction(Intent.ACTION_VIEW)
            .setData(Uri.parse("brebo-onsite://activate?token=emulator-only-auto-activation-token&start=1"));
        try(ActivityScenario<MainActivity> activity=ActivityScenario.launch(MainActivity.class)) {
            activity.onActivity(a->{
                Intent routing=new Intent(a.getIntent());
                a.onNewIntent(link);
                a.setIntent(routing);
            });
            assertMessage(activity,"Dit toestel is al gekoppeld. Ontkoppel het eerst als je een andere medewerker wilt activeren.");
            assertEquals("existing-emulator-device-token",new Vault(context).token());
            dismissMessage(activity);
        }
    }
    @Test public void deviceTokenRoundTripsThroughAndroidKeystore() throws Exception {
        String token="emulator-only-device-token";
        new Vault(context).save(token);
        assertEquals(token,new Vault(context).token());
        String stored=context.getSharedPreferences("vault",0).getString("token","");
        assertFalse(stored.contains(token));
        new Vault(context).clear();
        assertNull(new Vault(context).token());
    }
    @Test public void offlineEventAndUuidSurviveDatabaseReopen() throws Exception {
        String id;
        try(LocalStore store=new LocalStore(context)) {
            store.enqueue(zone,"in");
            id=store.pending().get(0).getString("event_id");
        }
        try(LocalStore reopened=new LocalStore(context)) {
            assertEquals(1,reopened.count());
            JSONObject event=reopened.pending().get(0);
            assertEquals(id,event.getString("event_id"));
            assertEquals("in",event.getJSONObject("event").getString("kind"));
            reopened.ack(id);
            assertEquals(0,reopened.count());
            assertEquals(id,reopened.history(java.time.Instant.now()).get(0).id());
            assertEquals("Verzonden naar Office",reopened.history(java.time.Instant.now()).get(0).status());
        }
    }
    @Test public void historyIsNotApprovalAndDeviceSwitchClearsSentRecords() throws Exception {
        new Vault(context).save("emulator-history-device-a");
        try(LocalStore store=new LocalStore(context)){
            store.enqueue(zone,"in");
            String id=store.pending().get(0).getString("event_id");
            store.ack(id);
            java.time.Instant now=java.time.Instant.now();
            assertEquals("Verzonden naar Office",store.history(now).get(0).status());
            JSONObject snapshot=new JSONObject().put("approved_events",new JSONObject().put(id,now.minusSeconds(60).toString()));
            store.applyApprovals(snapshot,now);
            assertEquals("Goedgekeurd in Office",store.history(now).get(0).status());
            assertTrue(store.history(now.plusSeconds(5*86400L)).isEmpty());
            store.applyApprovals(new JSONObject(),now);
            assertEquals("Goedgekeurd in Office",store.history(now).get(0).status());
            store.applyApprovals(new JSONObject().put("approved_events",new JSONObject()),now);
            assertEquals("Verzonden naar Office",store.history(now).get(0).status());
        }
        new Vault(context).save("emulator-history-device-b");
        try(LocalStore store=new LocalStore(context)){assertTrue(store.history(java.time.Instant.now()).isEmpty());}
    }
    @Test public void localDatabaseUpgradeKeepsQueuedEvents() throws Exception {
        context.deleteDatabase("onsite.db");
        java.io.File file=context.getDatabasePath("onsite.db");
        if(!file.getParentFile().exists())assertTrue(file.getParentFile().mkdirs());
        try(android.database.sqlite.SQLiteDatabase old=android.database.sqlite.SQLiteDatabase.openOrCreateDatabase(file,null)){
            old.execSQL("CREATE TABLE events(id TEXT PRIMARY KEY, payload TEXT NOT NULL, error TEXT)");
            old.execSQL("CREATE TABLE states(zone TEXT PRIMARY KEY, kind TEXT NOT NULL)");
            String id=java.util.UUID.randomUUID().toString();
            JSONObject event=Contract.event(zone,"in",id,java.time.Instant.now());
            old.execSQL("INSERT INTO events(id,payload) VALUES(?,?)",new Object[]{id,event.toString()});
            old.execSQL("INSERT INTO states(zone,kind) VALUES(?,?)",new Object[]{zone.key(),"in"});
            old.setVersion(1);
        }
        try(LocalStore upgraded=new LocalStore(context)){
            assertEquals(1,upgraded.pending().size());
            assertTrue(upgraded.insideZones().contains(zone.key()));
            String id=upgraded.pending().get(0).getString("event_id");
            upgraded.ack(id);
            assertEquals(0,upgraded.count());
            assertEquals(id,upgraded.history(java.time.Instant.now()).get(0).id());
        }
    }
    @Test public void linkedWorkspaceShowsFourTabsAndProjectWithoutZone() throws Exception {
        new Vault(context).save("emulator-workspace-device");
        Zones.prefs(context).edit().putString("bootstrap",
            "{\"employee\":{\"id\":\"42\",\"display_name\":\"Testmedewerker\",\"language\":\"pl\"},\"projects\":[{\"id\":\"123\",\"name\":\"Project zonder zone\",\"zones\":[]}]}").commit();
        try(ActivityScenario<MainActivity> activity=ActivityScenario.launch(MainActivity.class)){
            activity.onActivity(a->{
                android.view.View root=a.findViewById(android.R.id.content);
                for(int i=0;i<4;i++)assertNotNull(root.findViewWithTag("onsite.tab."+i));
                assertNotNull(findText(root,"Project zonder zone"));
                assertTrue(root.findViewWithTag("onsite.tab.1").performClick());
                assertNotNull(findText(a.findViewById(android.R.id.content),"Nog geen projectzone ingesteld"));
                assertTrue(a.findViewById(android.R.id.content).findViewWithTag("onsite.tab.2").performClick());
                assertNotNull(findText(a.findViewById(android.R.id.content),"Geen registraties voor deze dag."));
                assertTrue(a.findViewById(android.R.id.content).findViewWithTag("onsite.tab.3").performClick());
                assertNotNull(findText(a.findViewById(android.R.id.content),"Voorkeurstaal vanuit Office"));
            });
            assertEquals("emulator-workspace-device",new Vault(context).token());
            assertFalse(Zones.allowed(context));
        }
    }
    @Test public void duplicateArrivalIsSuppressedButDepartureIsRetained() throws Exception {
        try(LocalStore store=new LocalStore(context)) {
            store.enqueue(zone,"in");store.enqueue(zone,"in");store.enqueue(zone,"out");
            assertEquals(2,store.count());
            assertEquals("in",store.pending().get(0).getJSONObject("event").getString("kind"));
            assertEquals("out",store.pending().get(1).getJSONObject("event").getString("kind"));
        }
    }
    @Test public void officeRejectedEventRemainsVisibleAndStopsAutomaticRetries() throws Exception {
        try(LocalStore store=new LocalStore(context)) {
            store.enqueue(zone,"in");
            store.reject(store.pending().get(0).getString("event_id"),403);
            assertEquals(1,store.count());
            assertEquals(1,store.rejected());
            assertTrue(store.pending().isEmpty());
        }
    }
    @Test public void encryptedReportRetryRemainsBoundToDevice() throws Exception {
        String token="fixture-device-token-for-report-123456";
        new Vault(context).save(token);
        JSONObject report=new JSONObject().put("contract",ReportOutbox.CONTRACT)
            .put("event_id","00000000-0000-4000-8000-000000000001").put("original_text","fixture 1200 mm");
        ReportOutbox.enqueue(context,token,report);
        assertEquals(report.toString(),ReportOutbox.read(context,token).payload().toString());
        byte[] ciphertext=java.nio.file.Files.readAllBytes(new java.io.File(context.getNoBackupFilesDir(),"onsite-report.sealed").toPath());
        assertFalse(new String(ciphertext,java.nio.charset.StandardCharsets.UTF_8).contains("fixture 1200 mm"));
        try{ReportOutbox.read(context,"different-device-token");fail("Other identity must not read report");}catch(java.security.GeneralSecurityException expected){}
        try{ReportOutbox.enqueue(context,token,report);fail("Pending report must not be overwritten");}catch(java.io.IOException expected){}
        new Vault(context).clear();
        assertNull(ReportOutbox.read(context,token));
    }
    @Test public void selectedGalleryImageUsesBoundedJpegPipeline() throws Exception {
        android.graphics.Bitmap image=android.graphics.Bitmap.createBitmap(2000,1000,android.graphics.Bitmap.Config.ARGB_8888);
        image.eraseColor(android.graphics.Color.BLUE);
        java.io.ByteArrayOutputStream png=new java.io.ByteArrayOutputStream();
        try{assertTrue(image.compress(android.graphics.Bitmap.CompressFormat.PNG,100,png));}
        finally{image.recycle();}
        byte[] jpeg=ProjectReportsActivity.jpeg(png.toByteArray());
        assertTrue(jpeg.length<=1_500_000);
        android.graphics.Bitmap decoded=android.graphics.BitmapFactory.decodeByteArray(jpeg,0,jpeg.length);
        assertNotNull(decoded);
        try{assertEquals(1600,decoded.getWidth());assertEquals(800,decoded.getHeight());}
        finally{decoded.recycle();}
        try{ProjectReportsActivity.jpeg(new byte[]{1,2,3});fail("Invalid gallery image");}
        catch(java.io.IOException expected){}
    }
    @Test public void privatePdfAndVoiceSurviveEncryptedReportRetry() throws Exception {
        String token="fixture-device-token-for-attachments";
        new Vault(context).save(token);
        byte[] pdf="%PDF-1.4\n%%EOF\n".getBytes(java.nio.charset.StandardCharsets.US_ASCII);
        byte[] wave=VoiceCaptureDialog.canonicalWave(new byte[6400]);
        JSONObject report=new JSONObject().put("contract",ReportOutbox.CONTRACT)
            .put("event_id","00000000-0000-4000-8000-000000000002").put("original_text","");
        ReportAttachments.append(report,0,new ReportAttachments.Pdf("Private fixture.pdf",pdf),wave);
        ReportOutbox.enqueue(context,token,report);
        JSONObject reopened=ReportOutbox.read(context,token).payload();
        assertArrayEquals(pdf,java.util.Base64.getDecoder().decode(reopened.getJSONArray("documents").getJSONObject(0).getString("base64")));
        assertArrayEquals(wave,java.util.Base64.getDecoder().decode(reopened.getString("voice")));
        byte[] sealed=java.nio.file.Files.readAllBytes(new java.io.File(context.getNoBackupFilesDir(),"onsite-report.sealed").toPath());
        String ciphertext=new String(sealed,java.nio.charset.StandardCharsets.UTF_8);
        assertFalse(ciphertext.contains("Private fixture.pdf"));
        assertFalse(ciphertext.contains(java.util.Base64.getEncoder().encodeToString(pdf)));
        new Vault(context).clear();
        assertNull(ReportOutbox.read(context,token));
    }
    @Test public void monitoringCannotStartWithoutUserConsent() throws Exception {
        assertFalse(Zones.allowed(context));
        Zones.register(context,new JSONObject("{\"employee\":{\"id\":\"42\"},\"projects\":[]}"));
        assertFalse(Zones.prefs(context).getBoolean("registered",false));
        assertFalse(Zones.prefs(context).getBoolean("consent",false));
    }
}
