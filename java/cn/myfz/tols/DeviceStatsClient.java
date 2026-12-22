package cn.myfz.tols;

import android.content.Context;
import android.content.pm.PackageManager;
import android.os.Build;
import android.util.Base64;

import org.json.JSONArray;
import org.json.JSONObject;

import java.io.BufferedReader;
import java.io.InputStream;
import java.io.InputStreamReader;
import java.io.OutputStream;
import java.net.URL;
import java.net.URLEncoder;
import java.security.MessageDigest;
import java.security.SecureRandom;

import javax.crypto.Cipher;
import javax.crypto.Mac;
import javax.crypto.spec.IvParameterSpec;
import javax.crypto.spec.SecretKeySpec;
import javax.net.ssl.HttpsURLConnection;
import io.github.zeroaicy.util.Log;

// 统计客户端：AES-256-CBC + HMAC-SHA256，强制 HTTPS
// 与 server/config.php 的 app_key_b64 必须一致
public class DeviceStatsClient {

    // 示例 key，部署前请用 openssl rand -base64 32 重新生成，并同时改 PHP/Java
    private static final String APP_KEY_B64 = "REPLACE_WITH_32_BYTE_BASE64_KEY";
    private static final String ENDPOINT = "https://YOUR_EDGEONE_DOMAIN/totals";

    private static byte[] keyBytes() {
        return Base64.decode(APP_KEY_B64, Base64.DEFAULT);
    }

    private static String hex(byte[] data) {
        StringBuilder sb = new StringBuilder();
        for (byte b : data) {
            String h = Integer.toHexString(0xff & b);
            if (h.length() == 1) sb.append('0');
            sb.append(h);
        }
        return sb.toString();
    }

    private static String hmac(String prefix, String ivB64, String dataB64) throws Exception {
        Mac mac = Mac.getInstance("HmacSHA256");
        mac.init(new SecretKeySpec(keyBytes(), "HmacSHA256"));
        String text = prefix + "|" + ivB64 + "|" + dataB64;
        return hex(mac.doFinal(text.getBytes("UTF-8")));
    }

    private static String getAppVersion(Context context) {
        try {
            return context.getPackageManager().getPackageInfo(context.getPackageName(), 0).versionName;
        } catch (Exception e) {
            return "unknown";
        }
    }

    private static String encryptPayload(String plain) throws Exception {
        byte[] iv = new byte[16];
        new SecureRandom().nextBytes(iv);
        Cipher cipher = Cipher.getInstance("AES/CBC/PKCS5Padding");
        cipher.init(Cipher.ENCRYPT_MODE, new SecretKeySpec(keyBytes(), "AES"), new IvParameterSpec(iv));
        byte[] encrypted = cipher.doFinal(plain.getBytes("UTF-8"));
        String ivB64 = Base64.encodeToString(iv, Base64.NO_WRAP);
        String dataB64 = Base64.encodeToString(encrypted, Base64.NO_WRAP);
        String mac = hmac("1", ivB64, dataB64);
        return "v=1&iv=" + URLEncoder.encode(ivB64, "UTF-8")
                + "&data=" + URLEncoder.encode(dataB64, "UTF-8")
                + "&mac=" + URLEncoder.encode(mac, "UTF-8");
    }

    private static String decryptResponse(String responseBody) throws Exception {
        JSONObject resp = new JSONObject(responseBody);
        String ivB64 = resp.getString("iv");
        String dataB64 = resp.getString("data");
        String mac = resp.getString("mac");
        String expect = hmac("r", ivB64, dataB64);
        if (!MessageDigest.isEqual(expect.getBytes("UTF-8"), mac.getBytes("UTF-8"))) {
            throw new SecurityException("response mac mismatch");
        }
        byte[] iv = Base64.decode(ivB64, Base64.DEFAULT);
        byte[] data = Base64.decode(dataB64, Base64.DEFAULT);
        Cipher cipher = Cipher.getInstance("AES/CBC/PKCS5Padding");
        cipher.init(Cipher.DECRYPT_MODE, new SecretKeySpec(keyBytes(), "AES"), new IvParameterSpec(iv));
        return new String(cipher.doFinal(data), "UTF-8");
    }

    private static String readAll(InputStream in) throws Exception {
        BufferedReader br = new BufferedReader(new InputStreamReader(in, "UTF-8"));
        StringBuilder sb = new StringBuilder();
        String line;
        while ((line = br.readLine()) != null) sb.append(line);
        br.close();
        return sb.toString();
    }

    /**
     * 发送统计事件。
     * event: start / heartbeat / stats / stop
     */
    public static JSONObject send(Context context, String deviceId, String event, String version, String sessionId) throws Exception {
        if (deviceId == null || deviceId.trim().length() == 0) throw new IllegalArgumentException("empty deviceId");
        if (version == null || version.trim().length() == 0) version = getAppVersion(context);
        if (sessionId == null) sessionId = "";

        JSONObject payload = new JSONObject();
        payload.put("device_id", deviceId);
        payload.put("event", event);
        payload.put("version", version);
        payload.put("session_id", sessionId);
        payload.put("platform", Build.MANUFACTURER + " " + Build.MODEL);
        Log.d(payload.toString());
        return sendPayload(payload);
    }

    private static JSONObject sendPayload(JSONObject payload) throws Exception {
        URL url = new URL(ENDPOINT);
        if (!"https".equalsIgnoreCase(url.getProtocol())) {
            throw new SecurityException("HTTPS required");
        }

        HttpsURLConnection conn = (HttpsURLConnection) url.openConnection();
        conn.setConnectTimeout(8000);
        conn.setReadTimeout(8000);
        conn.setRequestMethod("POST");
        conn.setDoOutput(true);
        conn.setRequestProperty("Content-Type", "application/x-www-form-urlencoded; charset=UTF-8");
        conn.setRequestProperty("Accept", "application/json");

        String body = encryptPayload(payload.toString());
        OutputStream os = conn.getOutputStream();
        os.write(body.getBytes("UTF-8"));
        os.flush();
        os.close();

        int code = conn.getResponseCode();
        InputStream in = (code >= 200 && code < 300) ? conn.getInputStream() : conn.getErrorStream();
        String raw = in == null ? "" : readAll(in);
        conn.disconnect();

        if (raw.length() == 0) throw new Exception("empty response, HTTP " + code);
        String plain = decryptResponse(raw);
        JSONObject out = new JSONObject(plain);
        if (out.optBoolean("ok", false) == false) {
            throw new Exception("server error: " + out.optString("error", "unknown"));
        }
        return out;
    }

    // 自定义事件，类似友盟 MobClickAgent.onEvent
    public static JSONObject track(Context context, String deviceId, String name, String label, double value, String page, String version, String sessionId) throws Exception {
        if (version == null || version.trim().length() == 0) version = getAppVersion(context);
        JSONObject payload = new JSONObject();
        payload.put("device_id", deviceId);
        payload.put("event", "custom");
        payload.put("name", name);
        payload.put("label", label == null ? "" : label);
        payload.put("value", value);
        payload.put("page", page == null ? "" : page);
        payload.put("version", version);
        payload.put("session_id", sessionId == null ? "" : sessionId);
        payload.put("platform", Build.MANUFACTURER + " " + Build.MODEL);
        return sendPayload(payload);
    }

    // 批量上报，类似友盟本地缓存后的批量发送
    public static JSONObject sendBatch(Context context, String deviceId, JSONArray events, String version, String sessionId) throws Exception {
        if (version == null || version.trim().length() == 0) version = getAppVersion(context);
        JSONObject payload = new JSONObject();
        payload.put("device_id", deviceId);
        payload.put("version", version);
        payload.put("session_id", sessionId == null ? "" : sessionId);
        payload.put("platform", Build.MANUFACTURER + " " + Build.MODEL);
        payload.put("events", events);
        return sendPayload(payload);
    }

    public static JSONObject start(Context context, String deviceId, String version, String sessionId) throws Exception {
        return send(context, deviceId, "start", version, sessionId);
    }

    public static JSONObject heartbeat(Context context, String deviceId, String version, String sessionId) throws Exception {
        return send(context, deviceId, "heartbeat", version, sessionId);
    }

    public static JSONObject stats(Context context, String deviceId, String version, String sessionId) throws Exception {
        return send(context, deviceId, "stats", version, sessionId);
    }

    public static JSONObject stop(Context context, String deviceId, String version, String sessionId) throws Exception {
        return send(context, deviceId, "stop", version, sessionId);
    }

    // 可选：启动后台心跳线程，间隔建议 60 秒
    public static void startHeartbeat(final Context context, final String deviceId, final long intervalMs) {
        Thread t = new Thread(new Runnable() {
            public void run() {
                while (true) {
                    try {
                        heartbeat(context, deviceId, null, "");
                    } catch (Exception ignored) {
                    }
                    try {
                        Thread.sleep(intervalMs);
                    } catch (InterruptedException e) {
                        return;
                    }
                }
            }
        });
        t.setDaemon(true);
        t.start();
    }
}
