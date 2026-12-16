package nl.brebobv.onsite;
import android.content.*;
import android.database.Cursor;
import android.database.sqlite.*;
import org.json.*;
import java.time.Instant;
import java.util.*;

final class LocalStore extends SQLiteOpenHelper {
    LocalStore(Context c) { super(c,"onsite.db",null,2); }
    public void onCreate(SQLiteDatabase db) {
        db.execSQL("CREATE TABLE events(id TEXT PRIMARY KEY, payload TEXT NOT NULL, error TEXT)");
        db.execSQL("CREATE TABLE states(zone TEXT PRIMARY KEY, kind TEXT NOT NULL)");
        createSentHistory(db);
    }
    private static void createSentHistory(SQLiteDatabase db) {
        db.execSQL("CREATE TABLE sent_events(id TEXT PRIMARY KEY, payload TEXT NOT NULL, approved_at INTEGER)");
    }
    public void onUpgrade(SQLiteDatabase db,int a,int b) {
        if(a==1&&b==2){createSentHistory(db);return;}
        throw new IllegalStateException("Database-upgrade vereist.");
    }
    synchronized void enqueue(Contract.Zone z,String kind) throws Exception {
        SQLiteDatabase db=getWritableDatabase(); db.beginTransaction();
        try {
            try(Cursor c=db.rawQuery("SELECT kind FROM states WHERE zone=?",new String[]{z.key()})) {
                if(c.moveToFirst() && c.getString(0).equals(kind)) { db.setTransactionSuccessful(); return; }
            }
            String id=UUID.randomUUID().toString();
            ContentValues event=new ContentValues(); event.put("id",id); event.put("payload",Contract.event(z,kind,id,Instant.now()).toString());
            db.insertOrThrow("events",null,event);
            ContentValues state=new ContentValues(); state.put("zone",z.key()); state.put("kind",kind);
            db.insertWithOnConflict("states",null,state,SQLiteDatabase.CONFLICT_REPLACE);
            db.setTransactionSuccessful();
        } finally { db.endTransaction(); }
    }
    List<JSONObject> pending() throws Exception {
        List<JSONObject> result=new ArrayList<>();
        try(Cursor c=getReadableDatabase().rawQuery("SELECT payload FROM events WHERE error IS NULL ORDER BY rowid LIMIT 100",null)) {
            while(c.moveToNext()) result.add(new JSONObject(c.getString(0)));
        }
        return result;
    }
    void ack(String id) {
        SQLiteDatabase db=getWritableDatabase();db.beginTransaction();
        try {
            // Keep the original UUID and payload; acknowledgement is not hours approval.
            db.execSQL("INSERT OR IGNORE INTO sent_events(id,payload) SELECT id,payload FROM events WHERE id=? AND error IS NULL",new Object[]{id});
            db.delete("events","id=? AND error IS NULL",new String[]{id});
            db.setTransactionSuccessful();
        } finally {db.endTransaction();}
    }
    record Registration(String id,String project,String zone,String kind,Instant time,String status) {}
    List<Registration> history(Instant now)throws JSONException {
        List<Registration> rows=new ArrayList<>();
        String query="SELECT id,payload,error,0 AS sent,NULL AS approved_at FROM events UNION ALL SELECT id,payload,NULL,1,approved_at FROM sent_events";
        try(Cursor c=getReadableDatabase().rawQuery(query,null)){
            while(c.moveToNext()){
                boolean sent=c.getInt(3)==1;
                Long approved=c.isNull(4)?null:c.getLong(4);
                if(sent&&approved!=null&&now.toEpochMilli()-approved>=5L*86400000L)continue;
                JSONObject event=new JSONObject(c.getString(1)).getJSONObject("event");
                rows.add(new Registration(c.getString(0),event.getString("project_id"),event.getString("zone_id"),
                    event.getString("kind"),Instant.parse(event.getString("occurred_at")),
                    !sent?(c.isNull(2)?"Wacht op verzending":"Geweigerd door Office"):(approved==null?"Verzonden naar Office":"Goedgekeurd in Office")));
            }
        }
        rows.sort(Comparator.comparing(Registration::time).reversed());
        return rows;
    }
    /** An absent snapshot is not approval. Only authenticated bootstrap may call this. */
    void applyApprovals(JSONObject bootstrap,Instant now){
        if(!bootstrap.has("approved_events"))return;
        JSONObject approvals=bootstrap.optJSONObject("approved_events");
        if(approvals==null)return;
        // Parse the full snapshot before changing any existing approval metadata.
        Map<String,Long> valid=new HashMap<>();
        Iterator<String> keys=approvals.keys();
        while(keys.hasNext()){
            String key=keys.next();
            try{
                if(!UUID.fromString(key).toString().equalsIgnoreCase(key))continue;
                Object raw=approvals.get(key);
                if(!(raw instanceof String))return;
                Instant at=Instant.parse((String)raw);
                if(!at.isAfter(now))valid.put(key.toLowerCase(Locale.ROOT),at.toEpochMilli());
            }catch(JSONException|IllegalArgumentException|java.time.DateTimeException invalid){return;}
        }
        SQLiteDatabase db=getWritableDatabase();db.beginTransaction();
        try{
            db.execSQL("UPDATE sent_events SET approved_at=NULL");
            for(Map.Entry<String,Long> entry:valid.entrySet()){
                ContentValues values=new ContentValues();values.put("approved_at",entry.getValue());
                db.update("sent_events",values,"id=?",new String[]{entry.getKey()});
            }
            db.setTransactionSuccessful();
        }finally{db.endTransaction();}
    }
    Set<String> insideZones(){
        Set<String> result=new HashSet<>();
        try(Cursor c=getReadableDatabase().rawQuery("SELECT zone FROM states WHERE kind='in'",null)){
            while(c.moveToNext())result.add(c.getString(0));
        }
        return result;
    }
    String historyRevision(){
        try(Cursor c=getReadableDatabase().rawQuery("SELECT COUNT(*),COALESCE(MAX(rowid),0),COALESCE(SUM(approved_at),0) FROM sent_events",null)){
            c.moveToFirst();return c.getLong(0)+":"+c.getLong(1)+":"+c.getLong(2);
        }
    }
    void clearSentHistory(){getWritableDatabase().delete("sent_events",null,null);}
    void reject(String id,int status) { ContentValues v=new ContentValues();v.put("error","Office: "+status);getWritableDatabase().update("events",v,"id=?",new String[]{id}); }
    int count() { try(Cursor c=getReadableDatabase().rawQuery("SELECT COUNT(*) FROM events",null)) { c.moveToFirst();return c.getInt(0); } }
    int rejected() { try(Cursor c=getReadableDatabase().rawQuery("SELECT COUNT(*) FROM events WHERE error IS NOT NULL",null)) { c.moveToFirst();return c.getInt(0); } }
    void clearStates() { getWritableDatabase().delete("states",null,null); }
    void clear() {
        SQLiteDatabase db=getWritableDatabase();db.beginTransaction();
        try{
            db.delete("events",null,null);db.delete("states",null,null);db.delete("sent_events",null,null);
            db.setTransactionSuccessful();
        }finally{db.endTransaction();}
    }
}
