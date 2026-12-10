package nl.brebobv.onsite;

import android.app.Activity;
import android.app.AlertDialog;
import android.media.MediaPlayer;
import android.media.MediaRecorder;
import android.widget.Button;
import android.widget.LinearLayout;
import android.widget.TextView;
import java.io.File;

/** Local foreground preview only; no upload, recognition or translation. */
final class VoiceCaptureDialog {
    private final Activity activity;
    private AlertDialog dialog;
    private File file;
    private MediaRecorder recorder;
    private MediaPlayer player;
    private TextView status;
    private Button record, stop, play, discard;
    private boolean ready;

    VoiceCaptureDialog(Activity activity) { this.activity = activity; }

    void show() {
        close();
        File[] leftovers = activity.getCacheDir().listFiles((dir, name) ->
            name.startsWith("onsite-voice-") && name.endsWith(".m4a"));
        if (leftovers != null) for (File old : leftovers) old.delete();
        LinearLayout layout = new LinearLayout(activity);
        layout.setOrientation(LinearLayout.VERTICAL);
        int inset = Math.round(20 * activity.getResources().getDisplayMetrics().density);
        layout.setPadding(inset, inset, inset, inset);
        status = new TextView(activity);
        status.setText("Geen opname");
        layout.addView(status);
        record = button(layout, "Opnemen", this::start);
        stop = button(layout, "Stop opnemen", this::stop);
        play = button(layout, "Terugluisteren", this::play);
        discard = button(layout, "Verwijder opname", () -> {
            clearAudio(); status.setText("Geen opname"); controls();
        });
        TextView info = new TextView(activity);
        info.setText("Maximaal 2 minuten. Alleen lokaal; niet naar Office verzonden. Bij sluiten wordt de opname verwijderd.");
        layout.addView(info);
        dialog = new AlertDialog.Builder(activity).setTitle("Inspreken").setView(layout)
            .setNegativeButton("Sluiten", null).create();
        dialog.setOnDismissListener(d -> { clearAudio(); dialog = null; });
        controls();
        dialog.show();
    }

    private Button button(LinearLayout layout, String label, Runnable action) {
        Button b = new Button(activity);
        b.setText(label);
        b.setAllCaps(false);
        b.setOnClickListener(v -> action.run());
        layout.addView(b);
        return b;
    }

    @SuppressWarnings("deprecation")
    private void start() {
        clearAudio();
        try {
            file = File.createTempFile("onsite-voice-", ".m4a", activity.getCacheDir());
            recorder = new MediaRecorder();
            recorder.setAudioSource(MediaRecorder.AudioSource.MIC);
            recorder.setOutputFormat(MediaRecorder.OutputFormat.MPEG_4);
            recorder.setAudioEncoder(MediaRecorder.AudioEncoder.AAC);
            recorder.setAudioChannels(1);
            recorder.setAudioSamplingRate(16000);
            recorder.setOutputFile(file.getAbsolutePath());
            recorder.setMaxDuration(120000);
            recorder.setOnInfoListener((source, what, extra) -> {
                if (source == recorder && what == MediaRecorder.MEDIA_RECORDER_INFO_MAX_DURATION_REACHED)
                    finishRecording();
            });
            recorder.setOnErrorListener((source, what, extra) -> {
                if (source == recorder) { clearAudio(); status.setText("Opname mislukt."); controls(); }
            });
            recorder.prepare();
            recorder.start();
            status.setText("Opname actief");
        } catch (Exception e) {
            clearAudio();
            status.setText("Opnemen niet gelukt.");
        }
        controls();
    }

    private void stop() { finishRecording(); }

    private void finishRecording() {
        if (recorder == null) return;
        try { recorder.stop(); } catch (RuntimeException ignored) { }
        recorder.release();
        recorder = null;
        ready = false;
        if (file != null && file.length() > 0) {
            MediaPlayer check = new MediaPlayer();
            try {
                check.setDataSource(file.getAbsolutePath());
                check.prepare();
                ready = check.getDuration() > 0;
            } catch (Exception ignored) { }
            finally { check.release(); }
        }
        if (!ready) { clearAudio(); status.setText("Geen bruikbare opname."); }
        else status.setText("Lokale opname gereed");
        controls();
    }

    private void play() {
        if (player != null) { stopPlayer(); controls(); return; }
        if (!ready || file == null) return;
        try {
            player = new MediaPlayer();
            player.setDataSource(file.getAbsolutePath());
            player.setOnCompletionListener(p -> { if (p == player) { stopPlayer(); controls(); } });
            player.setOnErrorListener((p, what, extra) -> {
                if (p == player) { stopPlayer(); status.setText("Afspelen mislukt."); controls(); }
                return true;
            });
            player.prepare();
            player.start();
        } catch (Exception e) { stopPlayer(); status.setText("Afspelen mislukt."); }
        controls();
    }

    private void stopPlayer() {
        if (player != null) { player.release(); player = null; }
    }

    private void controls() {
        record.setEnabled(recorder == null && player == null);
        stop.setEnabled(recorder != null);
        play.setEnabled(ready && recorder == null);
        play.setText(player == null ? "Terugluisteren" : "Stop afspelen");
        discard.setEnabled(ready && recorder == null);
    }

    private void clearAudio() {
        if (recorder != null) {
            try { recorder.stop(); } catch (RuntimeException ignored) { }
            recorder.release();
            recorder = null;
        }
        stopPlayer();
        if (file != null) file.delete();
        file = null;
        ready = false;
    }

    void close() {
        clearAudio();
        if (dialog != null) { dialog.dismiss(); dialog = null; }
    }
}
