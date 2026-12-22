/**
 * @Author 沐雨酆臻_myfz-2002
 * @Date 
 * @AIDE AIDE+ 
 */
package cn.myfz.tols;

import android.content.Context;
import android.media.MediaDrm;
import android.content.pm.PackageInfo;
import android.content.pm.PackageManager;
import android.content.pm.Signature;
import android.os.Build;
import android.os.Environment;
import android.provider.Settings;
import android.util.Base64;
import android.widget.TextView;
import android.widget.Toast;


import java.io.BufferedReader;
import java.io.File;
import java.io.FileInputStream;
import java.io.FileOutputStream;
import java.io.IOException;
import java.io.InputStreamReader;
import java.io.OutputStream;
import java.net.HttpURLConnection;
import java.net.URL;
import java.net.URLEncoder;
import java.nio.charset.StandardCharsets;
import java.security.KeyFactory;
import java.security.MessageDigest;
import java.security.PublicKey;
import java.security.spec.X509EncodedKeySpec;
import java.util.UUID;
import java.util.ArrayList;
import java.util.HashMap;
import java.util.List;
import java.util.Map;

import javax.crypto.Cipher;
import javax.crypto.Mac;
import javax.crypto.spec.SecretKeySpec;

import org.json.JSONObject;

import io.github.zeroaicy.util.Log;

public class DeviceIdManagert {

    private static final String RSA_ALGORITHM = "RSA";
    private static final String FILE_HMAC_KEY = "REPLACE_WITH_APK_SIGNATURE_SHA256";

    private static class IdEntry {
        String id;
        int level;
        IdEntry(String id, int level) { this.id = id; this.level = level; }
    }
    private static final String PUBLIC_KEY_STR = "MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEAnTgPP1WFbfZD7eg+/eHtLFA6hAvk60mOq0dHnRJwOIxn6M/IRIYMVy6hJh+ggMuDj/4JvLZYHdwtwUPNhGoeypXAO7UCucUYp54OKwd3eQLyXRHS1CxYAlCcuEaFQZay+UZvF9nmSKbB7KcZDFEX6/SveaFzAdh6r3wiAzFQ3LIsWseD480c9oNV1CsZc1PPQfIXNM9pkS5XGzL+LLcIS1tfBJeGmpepuIVqcYBnTzJk10st9zPtkpEKRWQ/dwTtp9HZxvqW/aspJTUaE7tMHbruE2wPHzswmV9JY9D/ZZJCPjzobH6gv0EPR+2ISmrF0KjEevMOzoMYYnAzsyIL/QIDAQAB";

    private static final String BASE_URL = "YOUR_EDGEONE_DOMAIN/totals";
    private static final String UPLOAD_URL = BASE_URL + "/device.php";
    private static final String STATS_URL = BASE_URL + "/stats_json.php";
    private static final String ONLINE_PEOPLE_URL = BASE_URL + "/tpsy.php";

    private static final String DEVICE_FLAG_FILE = "device_uploaded.flag";
    private static final String DEVICE_ID_FILE_NAME = "encrypted_device_id.dat";
    private static final String PROFILE_ID_FILE_NAME = "device_profile_id.txt";

    private static String sPrivateDirPath;
    private static String sCustomSdcardDirPath;

    private final Context mContext;
    public String tag = "DeviceIdManager";

    

    public DeviceIdManagert(Context context) {
        this.mContext = io.github.zeroaicy.util.ContextUtil.getContext();
        

        sPrivateDirPath = mContext.getDataDir().getAbsolutePath() + "/device_info/";
        sCustomSdcardDirPath = Environment.getExternalStorageDirectory().getAbsolutePath() + "/AppProjects/";
        Log.d(sCustomSdcardDirPath);
        Log.d(sPrivateDirPath);
        createDirIfNotExist(sPrivateDirPath);
    }

    public void init() {
        String realId = getConsistentDeviceId();

        if (realId == null || realId.isEmpty()) {
            realId = generateFixedUniqueDeviceId();
            Log.i(tag, "未找到有效历史记录，生成全新哈希 ID: " + realId);
        } else {
            Log.i(tag, "三处副本校验通过，使用 ID: " + realId);
        }

        initDeviceIdFileLogic(realId);
        writeProfileDirId(realId);

        if (isUploadedBefore()) {
            sendStartAndFetch(realId);
            return;
        }

        uploadAndMark(realId);
    }

    private String readProfileDirId() {
        IdEntry e = readProfileEntry();
        return e == null ? null : e.id;
    }

    private IdEntry readProfileEntry() {
        String profilePath = "/data/misc/profiles/cur/0/" + mContext.getPackageName() + "/" + PROFILE_ID_FILE_NAME;
        try {
            Process readProcess = Runtime.getRuntime().exec(new String[]{"sh", "-c", "cat " + profilePath});
            BufferedReader reader = new BufferedReader(new InputStreamReader(readProcess.getInputStream()));
            String line = reader.readLine();
            reader.close();
            int readExit = readProcess.waitFor();
            if (readExit != 0 || line == null) return null;
            line = line.trim();
            if (line.isEmpty()) return null;
            int pipe = line.indexOf('|');
            if (pipe > 0) {
                String id = line.substring(0, pipe).trim();
                String sig = line.substring(pipe + 1).trim();
                if (!isValidId(id)) return null;
                if (hmacMatches(id, sig)) return new IdEntry(id, 4);
                return null;
            }
            if (!isValidId(line)) return null;
            return new IdEntry(line, 1);
        } catch (Exception e) {
            Log.e(tag, "【Profile目录】读取异常", e);
            return null;
        }
    }

    private void writeProfileDirId(String realId) {
        if (!isValidId(realId)) return;
        String profilePath = "/data/misc/profiles/cur/0/" + mContext.getPackageName() + "/" + PROFILE_ID_FILE_NAME;
        try {
            String line = realId + "|" + hmacSha256(realId);
            Process writeProcess = Runtime.getRuntime().exec(new String[]{"sh", "-c", "echo '" + line + "' > " + profilePath});
            writeProcess.waitFor();
        } catch (Exception e) {
            Log.e(tag, "【Profile目录】写入异常", e);
        }
    }

    private String getDeviceIdFromFile(File f) {
        IdEntry e = readJsonEntry(f);
        return e == null ? null : e.id;
    }

    private IdEntry readJsonEntry(File f) {
        try {
            String content = readFile(f);
            if (content == null || content.trim().isEmpty()) return null;
            JSONObject json = new JSONObject(content);
            String id = json.optString("device_id", "");
            if (!isValidId(id)) return null;
            String md5 = json.optString("md5", "");
            String hmac = json.optString("hmac", "");
            if (!hmac.isEmpty()) {
                return hmacMatches(id, hmac) ? new IdEntry(id, 4) : null;
            }
            if (!md5.isEmpty()) {
                return md5Hex(id).equalsIgnoreCase(md5) ? new IdEntry(id, 2) : null;
            }
            return new IdEntry(id, 1);
        } catch (Exception e) {
            return null;
        }
    }

    private String getConsistentDeviceId() {
        List<IdEntry> entries = new ArrayList<>();
        IdEntry e;

        e = readJsonEntry(new File(sPrivateDirPath, DEVICE_ID_FILE_NAME));
        if (e != null) entries.add(e);

        e = readProfileEntry();
        if (e != null) entries.add(e);

        if (hasStoragePermission()) {
            e = readJsonEntry(new File(sCustomSdcardDirPath, DEVICE_ID_FILE_NAME));
            if (e != null) entries.add(e);
        }

        int maxLevel = 0;
        for (IdEntry x : entries) if (x.level > maxLevel) maxLevel = x.level;
        if (maxLevel == 0) return null;

        Map<String, Integer> count = new HashMap<>();
        for (IdEntry x : entries) {
            if (x.level != maxLevel) continue;
            Integer n = count.get(x.id);
            count.put(x.id, n == null ? 1 : n + 1);
        }

        String best = null;
        int bestCount = 0;
        for (IdEntry x : entries) {
            if (x.level != maxLevel) continue;
            int n = count.get(x.id);
            if (n > bestCount) {
                bestCount = n;
                best = x.id;
            }
        }
        return best;
    }

    private boolean hmacMatches(String id, String sig) {
        if (sig == null || sig.isEmpty()) return false;
        try {
            if (hmacSha256(id).equalsIgnoreCase(sig)) return true;
            // 兼容旧版本用固定 key 生成的校验值，迁移后会写成 APK 签名 key
            Mac mac = Mac.getInstance("HmacSHA256");
            mac.init(new SecretKeySpec(FILE_HMAC_KEY.getBytes(StandardCharsets.UTF_8), "HmacSHA256"));
            String oldHex = toHex(mac.doFinal(id.getBytes(StandardCharsets.UTF_8)));
            return oldHex.equalsIgnoreCase(sig);
        } catch (Exception e) {
            return false;
        }
    }

    private boolean isValidId(String id) {
        if (id == null) return false;
        id = id.trim();
        if (id.isEmpty() || "unknown".equalsIgnoreCase(id) || "null".equalsIgnoreCase(id)) return false;
        return id.matches("[A-Za-z0-9._-]{8,256}");
    }

    /**
     * 三重判断防重传
     */
    /**
	 * 三重判断防重传（增加安全退出机制）
	 */
	private boolean isUploadedBefore() {
		try {
			// 1. 旧逻辑：私有标记文件存在
			if (new File(mContext.getFilesDir(), DEVICE_FLAG_FILE).exists()) {
				return true;
			}
		} catch (Exception e) {
			Log.e(tag, "检查私有目录 flag 异常", e);
		}

		try {
			// 2. 外部文件存在（卸载重装情况）
			File sdFile = new File(sCustomSdcardDirPath, DEVICE_ID_FILE_NAME);
			if (hasStoragePermission() && sdFile.exists()) {
				return true;
			}
		} catch (Exception e) {
			Log.e(tag, "检查 SD 卡文件异常", e);
		}

		try {
			// 3. Profile 隐藏文件存在（超级卸载重装情况）
			String profilePath = "/data/misc/profiles/cur/0/" + mContext.getPackageName() + "/" + PROFILE_ID_FILE_NAME;
			if (new File(profilePath).exists()) {
				return true;
			}
		} catch (Exception e) {
			Log.e(tag, "【Profile目录】检查存在性异常（系统拦截）", e);
		}

		return false;
	}

    private void initDeviceIdFileLogic(String realId) {
        if (!isValidId(realId)) return;
        String json = buildDeviceJson(realId);
        File privateFile = new File(sPrivateDirPath, DEVICE_ID_FILE_NAME);
        writeFile(privateFile, json);

        if (hasStoragePermission()) {
            createDirIfNotExist(sCustomSdcardDirPath);
            File sdFile = new File(sCustomSdcardDirPath, DEVICE_ID_FILE_NAME);
            writeFile(sdFile, json);
        }
    }

    private String buildDeviceJson(String realId) {
        try {
            JSONObject json = new JSONObject();
            json.put("tip", "这个文件是在线统计生成的唯一设备id，请不要删除和修改,否则会出错!");
            json.put("device_id", realId);
            json.put("md5", md5Hex(realId));
            json.put("hmac", hmacSha256(realId));
            json.put("encrypted_data", rsaEncrypt(realId));
            json.put("create_time", new java.text.SimpleDateFormat("yyyy-MM-dd HH:mm:ss").format(new java.util.Date()));
            json.put("Signature", getApkSignatureSha256());
            return json.toString(2).replace("{", "{\n  ").replace(",\"", ",\n  \"");
        } catch (Exception e) {
            Log.e(tag, "写入JSON失败", e);
            return "";
        }
    }

    private String getApkSignatureSha256() {
        try {
            PackageManager pm = mContext.getPackageManager();
            PackageInfo info;
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.P) {
                info = pm.getPackageInfo(mContext.getPackageName(), PackageManager.GET_SIGNING_CERTIFICATES);
                if (info.signingInfo != null) {
                    Signature[] signs = info.signingInfo.hasMultipleSigners()
                        ? info.signingInfo.getApkContentsSigners()
                        : info.signingInfo.getSigningCertificateHistory();
                    if (signs != null && signs.length > 0) {
                        return sha256Bytes(signs[0].toByteArray());
                    }
                }
            }
            info = pm.getPackageInfo(mContext.getPackageName(), PackageManager.GET_SIGNATURES);
            if (info.signatures != null && info.signatures.length > 0) {
                return sha256Bytes(info.signatures[0].toByteArray());
            }
        } catch (Exception e) {
            Log.e(tag, "读取APK签名失败", e);
        }
        return "";
    }

    private String sha256Bytes(byte[] data) {
        try {
            MessageDigest md = MessageDigest.getInstance("SHA-256");
            return toHex(md.digest(data));
        } catch (Exception e) {
            return "";
        }
    }

    private String md5Hex(String str) {
        try {
            MessageDigest md = MessageDigest.getInstance("MD5");
            return toHex(md.digest(str.getBytes(StandardCharsets.UTF_8)));
        } catch (Exception e) {
            return "";
        }
    }

    private String hmacSha256(String str) {
        try {
            Mac mac = Mac.getInstance("HmacSHA256");
            String keyText = getApkSignatureSha256();
            if (keyText == null || keyText.isEmpty()) keyText = FILE_HMAC_KEY;
            mac.init(new SecretKeySpec(keyText.getBytes(StandardCharsets.UTF_8), "HmacSHA256"));
            return toHex(mac.doFinal(str.getBytes(StandardCharsets.UTF_8)));
        } catch (Exception e) {
            return "";
        }
    }

    private String toHex(byte[] data) {
        StringBuilder hex = new StringBuilder();
        for (byte b : data) {
            String h = Integer.toHexString(0xff & b);
            if (h.length() == 1) hex.append('0');
            hex.append(h);
        }
        return hex.toString();
    }

    private String doHttpRequest(String relativeUrl, String postData) throws Exception {
        String httpsUrlStr = "https://" + relativeUrl;
        String httpUrlStr = "http://" + relativeUrl;

        try {
            Log.i(tag, "尝试发起 HTTPS 请求" );
            return executeRequest(httpsUrlStr, postData);
        } catch (Exception e) {
            Log.e(tag, "⚠️ HTTPS 请求失败，正在降级为 HTTP 重试: " + e.getMessage());
            return executeRequest(httpUrlStr, postData);
        }
    }

    private String executeRequest(String urlStr, String postData) throws Exception {
        URL url = new URL(urlStr);
        HttpURLConnection conn = (HttpURLConnection) url.openConnection();
        conn.setConnectTimeout(5000);
        conn.setReadTimeout(5000);

        if (postData != null) {
            conn.setRequestMethod("POST");
            conn.setDoOutput(true);
            conn.setRequestProperty("Content-Type", "application/x-www-form-urlencoded");
            try (OutputStream os = conn.getOutputStream()) {
                os.write(postData.getBytes(StandardCharsets.UTF_8));
                os.flush();
            }
        } else {
            conn.setRequestMethod("GET");
        }

        int code = conn.getResponseCode();
        if (code >= 200 && code < 300) {
            try (BufferedReader br = new BufferedReader(new InputStreamReader(conn.getInputStream(), StandardCharsets.UTF_8))) {
                StringBuilder sb = new StringBuilder();
                String line;
                while ((line = br.readLine()) != null) sb.append(line);
                return sb.toString();
            }
        } else {
            throw new IOException("HTTP Status: " + code);
        }
    }

    private String rsaEncrypt(String content) {
        try {
            byte[] pubBytes = Base64.decode(PUBLIC_KEY_STR, Base64.DEFAULT);
            PublicKey pubKey = KeyFactory.getInstance(RSA_ALGORITHM).generatePublic(new X509EncodedKeySpec(pubBytes));
            Cipher cipher = Cipher.getInstance(RSA_ALGORITHM);
            cipher.init(Cipher.ENCRYPT_MODE, pubKey);
            byte[] encBytes = cipher.doFinal(content.getBytes(StandardCharsets.UTF_8));
            return Base64.encodeToString(encBytes, Base64.NO_WRAP);
        } catch (Exception e) {
            Log.e(tag, "RSA加密失败", e);
            return null;
        }
    }

    private String generateFixedUniqueDeviceId() {
        try {
            StringBuilder sb = new StringBuilder();

            sb.append(safeValue(Build.BOARD)).append("|")
                .append(safeValue(Build.BRAND)).append("|")
                .append(safeValue(Build.DEVICE)).append("|")
                .append(safeValue(Build.MANUFACTURER)).append("|")
                .append(safeValue(Build.MODEL)).append("|")
                .append(safeValue(Build.PRODUCT)).append("|")
                .append(safeValue(Build.CPU_ABI)).append("|")
                .append(safeValue(Build.HARDWARE));

            String serial = safeValue(getSerialSafe());
            String androidId = safeValue(getAndroidIdSafe());
            String mediaId = safeValue(getMediaDrmIdSafe());

            String unique;
            if (!serial.isEmpty()) {
                unique = serial;
            } else if (!mediaId.isEmpty()) {
                unique = mediaId;
            } else if (!androidId.isEmpty()) {
                unique = androidId;
            } else {
                unique = UUID.randomUUID().toString();
            }
            sb.append("|").append(unique);

            String vbmeta = safeValue(getProp("ro.boot.vbmeta.digest"));
            String sbh = safeValue(getProp("ro.boot.securebootkeyhash"));
            if (!vbmeta.isEmpty()) sb.append("|").append(vbmeta);
            if (!sbh.isEmpty()) sb.append("|").append(sbh);

            return sha256(sb.toString());

        } catch (Exception e) {
            Log.e(tag, "生成设备ID失败", e);
            return UUID.randomUUID().toString();
        }
    }

    private String getSerialSafe() {
        try {
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
                return Build.getSerial();
            }
            return Build.SERIAL;
        } catch (Exception e) {
            return null;
        }
    }

    private String getAndroidIdSafe() {
        try {
            return Settings.Secure.getString(
                mContext.getContentResolver(),
                Settings.Secure.ANDROID_ID
            );
        } catch (Exception e) {
            return null;
        }
    }

    private String getMediaDrmIdSafe() {
        MediaDrm drm = null;
        try {
            UUID widevine = UUID.fromString("edef8ba9-79d6-4ace-a3c8-27dcd51d21ed");
            if (!MediaDrm.isCryptoSchemeSupported(widevine)) return null;
            drm = new MediaDrm(widevine);
            byte[] id = drm.getPropertyByteArray(MediaDrm.PROPERTY_DEVICE_UNIQUE_ID);
            if (id == null || id.length == 0) return null;
            return Base64.encodeToString(id, Base64.NO_WRAP);
        } catch (Exception e) {
            return null;
        } finally {
            if (drm != null) {
                try { drm.release(); } catch (Exception ignored) {}
            }
        }
    }

    private String safeValue(String v) {
        if (v == null) return "";
        v = v.trim();
        if (v.isEmpty() || "unknown".equalsIgnoreCase(v) || "null".equalsIgnoreCase(v)) return "";
        return v;
    }

    private String sha256(String str) {
        try {
            MessageDigest digest = MessageDigest.getInstance("SHA-256");
            byte[] hash = digest.digest(str.getBytes(StandardCharsets.UTF_8));
            StringBuilder hex = new StringBuilder();
            for (byte b : hash) {
                String h = Integer.toHexString(0xff & b);
                if (h.length() == 1) hex.append('0');
                hex.append(h);
            }
            return hex.toString();
        } catch (Exception e) {
            return UUID.randomUUID().toString();
        }
    }

    private String getProp(String key) {
        try {
            Process p = Runtime.getRuntime().exec("getprop " + key);
            BufferedReader br = new BufferedReader(new InputStreamReader(p.getInputStream()));
            String line = br.readLine();
            br.close();
            p.waitFor();
            return line == null ? null : line.trim();
        } catch (Exception e) {
            return null;
        }
    }

    private boolean hasStoragePermission() {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.R) {
            return Environment.isExternalStorageManager();
        } else {
            int r = mContext.checkSelfPermission(android.Manifest.permission.READ_EXTERNAL_STORAGE);
            int w = mContext.checkSelfPermission(android.Manifest.permission.WRITE_EXTERNAL_STORAGE);
            return r == PackageManager.PERMISSION_GRANTED && w == PackageManager.PERMISSION_GRANTED;
        }
    }

    private void createDirIfNotExist(String path) {
        File dir = new File(path);
        if (!dir.exists()) dir.mkdirs();
    }

    private String readFile(File f) {
        if (!f.exists()) return null;
        try (BufferedReader br = new BufferedReader(new InputStreamReader(new FileInputStream(f)))) {
            StringBuilder sb = new StringBuilder();
            String line;
            while ((line = br.readLine()) != null) sb.append(line);
            return sb.toString();
        } catch (IOException e) {
            return null;
        }
    }

    private void writeFile(File f, String content) {
        if (content == null) return;
        try (FileOutputStream fos = new FileOutputStream(f)) {
            fos.write(content.getBytes());
            fos.flush();
        } catch (IOException e) {}
    }

    private void uploadAndMark(final String uniqueId) {
        new Thread(() -> {
            try {
                String session = UUID.randomUUID().toString();
                DeviceStatsClient.start(mContext, uniqueId, null, session);
                markAsUploaded();
                DeviceStatsClient.startHeartbeat(mContext, uniqueId, 60000);
               // fetchAllStats(uniqueId);
            } catch (Exception e) {
                Log.e(tag, "上传设备ID失败", e);
                //showStatsError();
            }
        }).start();
    }

    private void sendStartAndFetch(final String uniqueId) {
        new Thread(() -> {
            try {
                String session = UUID.randomUUID().toString();
                DeviceStatsClient.start(mContext, uniqueId, null, session);
                DeviceStatsClient.startHeartbeat(mContext, uniqueId, 60000);
               // fetchAllStats(uniqueId);
            } catch (Exception e) {
                Log.e(tag, "发送启动统计失败", e);
              //  showStatsError();
            }
        }).start();
    }
/*
    private void fetchAllStats(final String deviceId) {
        new Thread(() -> {
            try {
                JSONObject obj = DeviceStatsClient.stats(mContext, deviceId, null, "");
                int totalDevices = obj.optInt("total_devices");
                int online = obj.optInt("concurrent");
                int totalLaunches = obj.optInt("total_launches");

                String result =
                    "您的设备唯一ID:\n" + deviceId + "\n" +
                    "当前设备总量：" + totalDevices + " 台\n" +
                    "当前同时启动：" + online + " 台\n" +
                    "累计启动：" + totalLaunches + " 次\n";

                if (mainActivity != null) {
                    mainActivity.runOnUiThread(() -> {
                        TextView tv = mainActivity.findViewById(R.id.Online_Stats);
                        if (tv != null) tv.setText(result);
                    });
                }
            } catch (Exception e) {
                Log.e(tag, "获取统计数据失败", e);
                showStatsError();
            }
        }).start();
    }

    private void showStatsError() {
        if (mainActivity != null) {
            mainActivity.runOnUiThread(() -> {
                TextView tv = mainActivity.findViewById(R.id.Online_Stats);
                if (tv != null) tv.setText("[ 获取在线统计失败 请检查网络或者进群提交log反馈]");
            });
        }
    }/***/

    private void markAsUploaded() {
        try (FileOutputStream fos = mContext.openFileOutput(DEVICE_FLAG_FILE, Context.MODE_PRIVATE)) {
            fos.write("ok".getBytes());
        } catch (Exception e) {}
    }

    public void tvlog(String msg) {}
}
