package pig.androiduse.helper;

import android.content.Context;
import android.hardware.display.DisplayManager;
import android.hardware.display.VirtualDisplay;
import android.media.MediaCodec;
import android.media.MediaCodecInfo;
import android.media.MediaCodecList;
import android.media.MediaFormat;
import android.os.SystemClock;
import android.util.Base64;
import android.view.Surface;

import org.json.JSONObject;

import java.io.ByteArrayOutputStream;
import java.nio.ByteBuffer;
import java.util.Arrays;

/** A bounded, in-memory H.264 snapshot of the main display. No recording file or media indexing. */
final class MainScreenCapture {
    private static final String MIME = MediaFormat.MIMETYPE_VIDEO_AVC;
    private static final long FRAME_TIMEOUT_MS = 1500;
    private static final int MAX_BYTES = 4 * 1024 * 1024;

    static JSONObject capture(Context context, int maxShort, int maxLong) throws Exception {
        if (maxShort < 2 || maxLong < maxShort || maxLong > 2048) {
            throw new IllegalArgumentException("invalid screenshot bounds");
        }
        int[] raw = AgentDisplay.logicalSize(0);
        double scale = Math.min(1.0, Math.min((double) maxShort / Math.min(raw[0], raw[1]),
            (double) maxLong / Math.max(raw[0], raw[1])));
        int width = Math.max(2, ((int) Math.round(raw[0] * scale)) & ~1);
        int height = Math.max(2, ((int) Math.round(raw[1] * scale)) & ~1);
        MediaFormat format = MediaFormat.createVideoFormat(MIME, width, height);
        format.setInteger(MediaFormat.KEY_COLOR_FORMAT, MediaCodecInfo.CodecCapabilities.COLOR_FormatSurface);
        format.setInteger(MediaFormat.KEY_BIT_RATE, 20_000_000);
        format.setInteger(MediaFormat.KEY_FRAME_RATE, 30);
        format.setInteger(MediaFormat.KEY_I_FRAME_INTERVAL, 1);

        MediaCodec codec = createHardwareEncoder(format, width, height);
        Surface surface = null;
        VirtualDisplay display = null;
        try {
            surface = codec.createInputSurface();
            codec.start();
            // Mirror only the main display using the shell's existing capture permission. Never
            // request a secure display, wake the screen, or create an independently focused app.
            DisplayManager manager = AgentDisplay.displayManager(context);
            display = manager.createVirtualDisplay("pig-main-snapshot", width, height,
                Math.max(1, context.getResources().getDisplayMetrics().densityDpi), surface,
                DisplayManager.VIRTUAL_DISPLAY_FLAG_AUTO_MIRROR);
            if (display == null) {
                throw new IllegalStateException("main display mirroring unavailable");
            }
            byte[] h264 = firstFrame(codec);
            if (!Arrays.equals(raw, AgentDisplay.logicalSize(0))) {
                throw new IllegalStateException("main display rotated during capture");
            }
            return new JSONObject().put("h264", Base64.encodeToString(h264, Base64.NO_WRAP))
                .put("raw_width", raw[0]).put("raw_height", raw[1]).put("width", width).put("height", height)
                .put("encoder", codec.getName());
        } finally {
            try {
                if (display != null) display.release();
            } finally {
                try {
                    codec.release();
                } finally {
                    if (surface != null) surface.release();
                }
            }
        }
    }

    /** Select a real hardware encoder, never silently substitute a CPU video encoder. */
    private static MediaCodec createHardwareEncoder(MediaFormat format, int width, int height) throws Exception {
        Exception last = null;
        for (MediaCodecInfo info : new MediaCodecList(MediaCodecList.REGULAR_CODECS).getCodecInfos()) {
            if (!info.isEncoder() || !info.isHardwareAccelerated() || !Arrays.asList(info.getSupportedTypes()).contains(MIME)) continue;
            MediaCodec codec = null;
            try {
                MediaCodecInfo.CodecCapabilities caps = info.getCapabilitiesForType(MIME);
                if (!caps.getVideoCapabilities().isSizeSupported(width, height)) continue;
                codec = MediaCodec.createByCodecName(info.getName());
                codec.configure(format, null, null, MediaCodec.CONFIGURE_FLAG_ENCODE);
                return codec;
            } catch (Exception e) {
                last = e;
                if (codec != null) codec.release();
            }
        }
        throw new IllegalStateException("no compatible hardware H.264 encoder", last);
    }

    /** Collect codec configuration and the first independently decodable, complete key frame. */
    private static byte[] firstFrame(MediaCodec codec) {
        ByteArrayOutputStream config = new ByteArrayOutputStream();
        ByteArrayOutputStream frame = new ByteArrayOutputStream();
        MediaCodec.BufferInfo info = new MediaCodec.BufferInfo();
        long deadline = SystemClock.elapsedRealtime() + FRAME_TIMEOUT_MS;
        boolean keyFrame = false;
        while (SystemClock.elapsedRealtime() < deadline) {
            int index = codec.dequeueOutputBuffer(info, 20_000);
            if (index == MediaCodec.INFO_OUTPUT_FORMAT_CHANGED) {
                if (config.size() == 0) {
                    MediaFormat output = codec.getOutputFormat();
                    for (String key : new String[] {"csd-0", "csd-1"}) {
                        ByteBuffer bytes = output.getByteBuffer(key);
                        if (bytes != null) append(config, bytes.duplicate());
                    }
                }
                continue;
            }
            if (index < 0) continue;
            try {
                if (info.size <= 0) continue;
                ByteBuffer bytes = codec.getOutputBuffer(index);
                if (bytes == null) continue;
                bytes.position(info.offset).limit(info.offset + info.size);
                if ((info.flags & MediaCodec.BUFFER_FLAG_CODEC_CONFIG) != 0) {
                    config.reset();
                    append(config, bytes);
                    continue;
                }
                if ((info.flags & MediaCodec.BUFFER_FLAG_KEY_FRAME) != 0) keyFrame = true;
                if (!keyFrame) continue;
                append(frame, bytes);
                if ((info.flags & MediaCodec.BUFFER_FLAG_PARTIAL_FRAME) == 0) {
                    byte[] encoded = frame.toByteArray();
                    if (config.size() + encoded.length > MAX_BYTES) throw new IllegalStateException("H.264 frame too large");
                    config.write(encoded, 0, encoded.length);
                    return config.toByteArray();
                }
            } finally {
                codec.releaseOutputBuffer(index, false);
            }
        }
        throw new IllegalStateException("hardware encoder did not produce a key frame in time");
    }

    private static void append(ByteArrayOutputStream target, ByteBuffer source) {
        if (source.remaining() > MAX_BYTES - target.size()) throw new IllegalStateException("H.264 frame too large");
        byte[] bytes = new byte[source.remaining()];
        source.get(bytes);
        target.write(bytes, 0, bytes.length);
    }
}
