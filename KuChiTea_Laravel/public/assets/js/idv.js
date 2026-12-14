/*
 * Identity verification (browser side).
 *  - ID scan:   Tesseract.js (open-source OCR) reads the text on the ID.
 *  - Face:      face-api.js (open-source) finds the face on the ID photo and on the live camera
 *               and turns each face into 128 numbers (a descriptor, not a picture).
 * The server (api/idv.php) re-checks the OCR text and compares the descriptors itself,
 * and it only unlocks the next step when the previous one passed.
 */
(function () {
    "use strict";

    var app = document.getElementById("idvApp");
    if (!app) return;

    var API = app.dataset.api;
    var CSRF = app.dataset.csrf;
    var HOME = app.dataset.home;
    var LOGIN = app.dataset.login;

    var CDN = {
        face:  "https://cdn.jsdelivr.net/npm/@vladmandic/face-api@1.7.13/dist/face-api.js",
        model: "https://cdn.jsdelivr.net/npm/@vladmandic/face-api@1.7.13/model/",
        tess:  "https://cdn.jsdelivr.net/npm/tesseract.js@5.1.1/dist/tesseract.min.js"
    };

    var TYPES = {
        philsys: "Philippine National ID (PhilSys)",
        drivers: "Driver's License (LTO)",
        passport: "Philippine Passport",
        umid: "UMID",
        school: "School ID (not government-issued)"
    };

    var POSES = ["straight", "left", "right", "closer", "farther"];
    var SAY = {
        straight: "Look straight at the camera",
        left: "Slowly turn your head to the left",
        right: "Now turn your head to the right",
        closer: "Move closer to the camera",
        farther: "Move slightly farther away"
    };

    var st = {
        type: "philsys",
        file: null,
        libsReady: null,
        stream: null,
        running: false,
        busy: false,
        timer: null,
        poseIdx: 0,
        hold: 0,
        caps: {},
        stepStart: 0
    };

    function $(id) { return document.getElementById(id); }

    // ------------------------------------------------------------ small helpers

    function notice(type, msg) {
        var box = $("notice");
        if (!msg) { box.innerHTML = ""; return; }
        var d = document.createElement("div");
        d.className = "alert alert-" + type;
        d.setAttribute("role", "alert");
        d.textContent = msg;
        box.innerHTML = "";
        box.appendChild(d);
        box.scrollIntoView({ behavior: "smooth", block: "nearest" });
    }

    function post(action, data) {
        var fd = new FormData();
        fd.append("csrf", CSRF);
        fd.append("action", action);
        Object.keys(data || {}).forEach(function (k) { fd.append(k, data[k]); });

        return fetch(API, { method: "POST", body: fd, credentials: "same-origin" })
            .then(function (r) {
                return r.json().catch(function () { return { ok: false, error: "Unexpected answer from the server." }; });
            })
            .then(function (res) {
                // The sign-in expired (or the account is already verified): go back to the login page.
                if (res && res.login) {
                    notice("danger", res.error || "Please sign in again.");
                    setTimeout(function () { window.location.href = LOGIN; }, 2200);
                }
                return res;
            })
            .catch(function () { return { ok: false, error: "Cannot reach the server. Is XAMPP running?" }; });
    }

    function loadScript(src) {
        return new Promise(function (res, rej) {
            var s = document.createElement("script");
            s.src = src;
            s.onload = res;
            s.onerror = function () { rej(new Error("Could not load " + src)); };
            document.head.appendChild(s);
        });
    }

    // ------------------------------------------------------------ stepper + panes

    var PANE_OF = { start: "start", upload: "upload", scan: "scan", face: "face", info: "info", done: "done", failed: "failed" };
    var CUR_STEP = { start: 0, upload: 1, scan: 2, face: 3, info: 5, done: 6, failed: 0 };

    function setStage(stage, matching) {
        document.querySelectorAll(".idv-pane").forEach(function (p) {
            p.classList.toggle("show", p.dataset.pane === (PANE_OF[stage] || "start"));
        });

        var cur = CUR_STEP[stage] || 0;
        if (stage === "face" && matching) cur = 4;

        document.querySelectorAll("#stepper li").forEach(function (li) {
            var n = +li.dataset.step;
            li.classList.toggle("ok", cur > 0 && (n < cur || stage === "done"));
            li.classList.toggle("on", n === cur && stage !== "done");
        });
    }

    function showFailed(msg) {
        stopCamera();
        $("failMsg").textContent = msg || "The verification could not be completed.";
        setStage("failed");
    }

    // ------------------------------------------------------------ libraries (OCR + face)

    function ensureLibs(onStatus) {
        if (st.libsReady) return st.libsReady;

        st.libsReady = (async function () {
            if (onStatus) onStatus("Loading face and text recognition tools…", 6);
            if (!window.faceapi) await loadScript(CDN.face);
            if (!window.Tesseract) await loadScript(CDN.tess);

            if (window.faceapi.tf && window.faceapi.tf.ready) await window.faceapi.tf.ready();

            var nets = window.faceapi.nets;
            if (onStatus) onStatus("Loading face models…", 14);
            await nets.ssdMobilenetv1.loadFromUri(CDN.model);
            await nets.tinyFaceDetector.loadFromUri(CDN.model);
            await nets.faceLandmark68Net.loadFromUri(CDN.model);
            await nets.faceRecognitionNet.loadFromUri(CDN.model);
        })().catch(function (e) {
            st.libsReady = null;     // allow another try
            throw e;
        });

        return st.libsReady;
    }

    // ------------------------------------------------------------ image preparation for OCR / face

    function loadImage(file) {
        return new Promise(function (res, rej) {
            var url = URL.createObjectURL(file);
            var im = new Image();
            im.onload = function () { res({ im: im, url: url }); };
            im.onerror = function () { URL.revokeObjectURL(url); rej(new Error("The image could not be opened.")); };
            im.src = url;
        });
    }

    function drawScaled(im, targetW) {
        var scale = Math.max(0.4, Math.min(2.5, targetW / im.naturalWidth));
        var c = document.createElement("canvas");
        c.width = Math.round(im.naturalWidth * scale);
        c.height = Math.round(im.naturalHeight * scale);
        c.getContext("2d").drawImage(im, 0, 0, c.width, c.height);
        return c;
    }

    // Simple 3x3 sharpen so thin digits stay separate.
    function sharpen(src, w, h) {
        var out = new Uint8ClampedArray(src.length);
        out.set(src);
        for (var y = 1; y < h - 1; y++) {
            for (var x = 1; x < w - 1; x++) {
                var p = y * w + x;
                out[p] = 5 * src[p] - src[p - 1] - src[p + 1] - src[p - w] - src[p + w];
            }
        }
        return out;
    }

    // Grayscale + contrast stretch (mode "gray") or black/white with Otsu threshold (mode "bw").
    function enhance(canvas, mode) {
        var out = document.createElement("canvas");
        out.width = canvas.width;
        out.height = canvas.height;
        var ctx = out.getContext("2d");
        ctx.drawImage(canvas, 0, 0);

        var img = ctx.getImageData(0, 0, out.width, out.height);
        var d = img.data, n = d.length / 4, i;
        var gray = new Uint8ClampedArray(n);
        var hist = new Array(256).fill(0);

        for (i = 0; i < n; i++) {
            // "red"/"redsharp": use only the red channel. Blue ink (the PhilSys number) is dark there, but pale in normal grayscale.
            var g = (mode === "red" || mode === "redsharp")
                ? d[i * 4]
                : Math.round(0.299 * d[i * 4] + 0.587 * d[i * 4 + 1] + 0.114 * d[i * 4 + 2]);
            gray[i] = g;
            hist[g]++;
        }

        // 2nd and 98th percentile for the stretch
        var acc = 0, lo = 0, hi = 255;
        for (i = 0; i < 256; i++) { acc += hist[i]; if (acc >= n * 0.02) { lo = i; break; } }
        acc = 0;
        for (i = 255; i >= 0; i--) { acc += hist[i]; if (acc >= n * 0.02) { hi = i; break; } }
        if (hi <= lo) { lo = 0; hi = 255; }

        var thr = 128;
        if (mode === "bw") {
            var sum = 0, sumB = 0, wB = 0, best = -1;
            for (i = 0; i < 256; i++) sum += i * hist[i];
            for (i = 0; i < 256; i++) {
                wB += hist[i];
                if (!wB) continue;
                var wF = n - wB;
                if (!wF) break;
                sumB += i * hist[i];
                var mB = sumB / wB, mF = (sum - sumB) / wF;
                var between = wB * wF * (mB - mF) * (mB - mF);
                if (between > best) { best = between; thr = i; }
            }
        }

        var vals = new Uint8ClampedArray(n);
        for (i = 0; i < n; i++) {
            var v = gray[i];
            if (mode === "bw") v = v > thr ? 255 : 0;
            else v = Math.max(0, Math.min(255, Math.round((v - lo) * 255 / (hi - lo))));
            vals[i] = v;
        }
        if (mode === "redsharp") vals = sharpen(vals, out.width, out.height);
        for (i = 0; i < n; i++) d[i * 4] = d[i * 4 + 1] = d[i * 4 + 2] = vals[i];
        ctx.putImageData(img, 0, 0);
        return out;
    }

    // ------------------------------------------------------------ START

    // Leave: cancel the sign-in and go back to the login page.
    ["btnLeave", "btnLeave2"].forEach(function (id) {
        var b = $(id);
        if (!b) return;
        b.addEventListener("click", async function (e) {
            e.preventDefault();
            stopCamera();
            await post("reset");
            window.location.href = LOGIN;
        });
    });

    $("btnStart").addEventListener("click", async function () {
        notice("", "");
        var btn = this;
        btn.disabled = true;

        var type = (document.querySelector('input[name="idtype"]:checked') || {}).value || "philsys";
        var res = await post("start", { type: type, consent: $("consent").checked ? "1" : "0" });
        btn.disabled = false;

        if (!res.ok) { notice("danger", res.error || "Could not start."); return; }

        st.type = type;
        $("typeLabel").textContent = TYPES[type];
        setStage("upload");
    });

    // ------------------------------------------------------------ 1. UPLOAD

    $("idFile").addEventListener("change", function () {
        var f = this.files && this.files[0];
        var prev = $("idPreview");
        st.file = null;
        $("btnScan").disabled = true;
        prev.style.display = "none";
        if (!f) return;

        if (!/^image\/(jpeg|png|webp)$/.test(f.type)) {
            notice("danger", "Please choose a JPG, PNG or WEBP photo of your ID.");
            this.value = "";
            return;
        }
        if (f.size > 6 * 1024 * 1024) {
            notice("danger", "That image is larger than 6 MB. Please choose a smaller photo.");
            this.value = "";
            return;
        }

        notice("", "");
        st.file = f;
        prev.src = URL.createObjectURL(f);
        prev.style.display = "block";
        $("btnScan").disabled = false;
    });

    function scanProgress(msg, pct) {
        $("scanMsg").textContent = msg;
        $("scanBar").style.width = Math.max(0, Math.min(100, pct)) + "%";
    }

    $("btnScan").addEventListener("click", async function () {
        if (!st.file) return;
        notice("", "");
        this.disabled = true;

        // 1. send the picture to the server (type, size and content are checked there)
        var up = await post("upload", { id_image: st.file });
        if (!up.ok) {
            notice("danger", up.error || "The upload failed. Please try again.");
            this.disabled = false;
            return;
        }

        setStage("scan");
        scanProgress("Preparing…", 3);

        var loaded;
        try {
            // 2. tools
            await ensureLibs(scanProgress);

            // 3. read the image in the browser
            loaded = await loadImage(st.file);
            var big = drawScaled(loaded.im, 2200);

            // 4. OCR
            scanProgress("Reading the text on your ID…", 20);
            var worker = await window.Tesseract.createWorker("eng", 1, {
                logger: function (m) {
                    if (m.status === "recognizing text") scanProgress("Reading the text on your ID…", 20 + Math.round(m.progress * 55));
                }
            });

            var text = "", text2 = "", text3 = "", digits = "", conf = 0;
            try {
                // Pass 1: grayscale, normal page layout
                await worker.setParameters({ tessedit_pageseg_mode: "3", preserve_interword_spaces: "1" });
                var r1 = await worker.recognize(enhance(big, "gray"));
                text = r1.data.text || "";
                conf = r1.data.confidence || 0;

                // Pass 2: black/white, sparse text (catches fields that pass 1 mixed up). Kept separate, not mixed into pass 1.
                scanProgress("Double-checking the text…", 62);
                await worker.setParameters({ tessedit_pageseg_mode: "11" });
                var r2 = await worker.recognize(enhance(big, "bw"));
                text2 = r2.data.text || "";

                // Pass 2b: red channel, normal layout. Fills in fields (like the date of birth) that grayscale misread.
                scanProgress("Double-checking the text…", 66);
                await worker.setParameters({ tessedit_pageseg_mode: "3", preserve_interword_spaces: "1" });
                var r2b = await worker.recognize(enhance(drawScaled(loaded.im, 1600), "red"));
                text3 = r2b.data.text || "";
                conf = Math.max(conf, r1.data.confidence || 0, (r2.data.confidence || 0) * 0.95);

                // Pass 3: digits only, so 0/O, 1/I and 5/S are not confused in the ID number
                scanProgress("Reading the ID number…", 74);
                await worker.setParameters({ tessedit_pageseg_mode: "11", tessedit_char_whitelist: "0123456789-" });
                // Several readings (red channel, two sizes). Each reading is separated by "=====";
                // the server keeps the 16-digit number that most readings agree on.
                var digitRuns = [[1000, "redsharp", "11"], [1000, "redsharp", "3"], [1600, "red", "3"], [1600, "redsharp", "11"]];
                digits = "";
                for (var k = 0; k < digitRuns.length; k++) {
                    scanProgress("Reading the ID number…", 74 + k * 3);
                    await worker.setParameters({ tessedit_pageseg_mode: digitRuns[k][2] });
                    var rk = await worker.recognize(enhance(drawScaled(loaded.im, digitRuns[k][0]), digitRuns[k][1]));
                    digits += (rk.data.text || "") + "\n=====\n";
                }
                await worker.setParameters({ tessedit_pageseg_mode: "11" });
                var r3 = await worker.recognize(enhance(big, "gray"));
                digits += (r3.data.text || "");
            } finally {
                await worker.terminate();
            }

            // 5. the photo on the ID
            scanProgress("Looking for the photo on your ID…", 88);
            var faceCanvas = drawScaled(loaded.im, 1280);
            var dets = await window.faceapi
                .detectAllFaces(faceCanvas, new window.faceapi.SsdMobilenetv1Options({ minConfidence: 0.3 }))
                .withFaceLandmarks()
                .withFaceDescriptors();

            var idDesc = null;
            if (dets.length) {
                dets.sort(function (a, b) {
                    return b.detection.box.width * b.detection.box.height - a.detection.box.width * a.detection.box.height;
                });
                idDesc = Array.from(dets[0].descriptor);
            }

            // 6. the server checks the text and decides
            scanProgress("Checking the information…", 95);
            var res = await post("scan", {
                ocr_text: text,
                ocr_text2: text2,
                ocr_text3: text3,
                ocr_digits: digits,
                ocr_conf: conf,
                id_desc: JSON.stringify(idDesc)
            });

            if (res.ok) {
                scanProgress("Done", 100);
                notice("success", "ID scanned successfully. Next: face registration.");
                resetFaceUi();
                setStage("face");
            } else if (res.locked) {
                showFailed(res.message);
            } else {
                notice("warning", (res.message || res.error || "The ID could not be scanned.") +
                    (res.tries_left !== undefined ? " (" + res.tries_left + " tries left)" : ""));
                st.file = null;
                $("idFile").value = "";
                $("idPreview").style.display = "none";
                $("btnScan").disabled = true;
                setStage("upload");
            }
        } catch (e) {
            notice("danger", "The scan could not run: " + (e && e.message ? e.message : e) +
                ". These tools load from the internet, so check your connection and try again.");
            $("btnScan").disabled = false;
            setStage("upload");
        } finally {
            if (loaded) URL.revokeObjectURL(loaded.url);
        }
    });

    // ------------------------------------------------------------ 3 + 4. FACE

    var cam = $("cam"), overlay = $("camOverlay");
    var probe = document.createElement("canvas");
    probe.width = 64;
    probe.height = 48;

    function resetFaceUi() {
        st.poseIdx = 0;
        st.hold = 0;
        st.caps = {};
        document.querySelectorAll("#todo li").forEach(function (li) {
            li.className = "";
            li.querySelector("i").className = "bi bi-circle";
        });
        $("matchMsg").textContent = "";
        $("camSay").textContent = "Press “Start camera”.";
        $("btnCam").style.display = "";
        $("btnRetryFace").style.display = "none";
        chip("chipFace", "", "Face visible");
        chip("chipLight", "", "Lighting");
        markCurrent();
    }

    function markCurrent() {
        document.querySelectorAll("#todo li").forEach(function (li) {
            if (li.dataset.pose === POSES[st.poseIdx]) li.classList.add("cur");
        });
    }

    function chip(id, cls, text) {
        var c = $(id);
        c.className = "idv-chip" + (cls ? " " + cls : "");
        c.textContent = text;
    }

    function stopCamera() {
        st.running = false;
        clearTimeout(st.timer);
        if (st.stream) {
            st.stream.getTracks().forEach(function (t) { t.stop(); });
            st.stream = null;
        }
        cam.srcObject = null;
        var ctx = overlay.getContext("2d");
        ctx.clearRect(0, 0, overlay.width, overlay.height);
    }

    async function startCamera() {
        notice("", "");

        if (!window.isSecureContext || !navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
            notice("danger", "The camera only works on https:// or on http://localhost. Open this page as http://localhost/… on the computer that runs XAMPP.");
            return;
        }

        $("btnCam").disabled = true;
        $("camSay").textContent = "Loading…";

        try {
            await ensureLibs();
            st.stream = await navigator.mediaDevices.getUserMedia({
                video: { facingMode: "user", width: { ideal: 640 }, height: { ideal: 480 } },
                audio: false
            });
            cam.srcObject = st.stream;
            await cam.play();
        } catch (e) {
            $("btnCam").disabled = false;
            $("camSay").textContent = "Press “Start camera”.";
            var denied = e && (e.name === "NotAllowedError" || e.name === "SecurityError");
            notice("danger", denied
                ? "Camera permission was blocked. Allow the camera for this page (lock icon in the address bar) and try again."
                : "The camera or the face tools could not start: " + (e && e.message ? e.message : e));
            return;
        }

        $("btnCam").style.display = "none";
        $("btnCam").disabled = false;
        $("btnRetryFace").style.display = "none";

        overlay.width = cam.videoWidth || 640;
        overlay.height = cam.videoHeight || 480;

        st.poseIdx = 0;
        st.hold = 0;
        st.caps = {};
        st.baseSize = 0;
        st.stepStart = Date.now();
        st.running = true;
        st.busy = false;
        markCurrent();
        $("camSay").textContent = SAY[POSES[0]];
        tick();
    }

    // average brightness (0-255) of the face area
    function brightness(box) {
        var W = cam.videoWidth, H = cam.videoHeight;
        var ctx = probe.getContext("2d");
        ctx.drawImage(
            cam,
            Math.max(0, box.x), Math.max(0, box.y),
            Math.max(1, Math.min(W - box.x, box.width)), Math.max(1, Math.min(H - box.y, box.height)),
            0, 0, probe.width, probe.height
        );
        var d = ctx.getImageData(0, 0, probe.width, probe.height).data, s = 0, n = d.length / 4;
        for (var i = 0; i < d.length; i += 4) s += 0.299 * d[i] + 0.587 * d[i + 1] + 0.114 * d[i + 2];
        return s / n;
    }

    // Smaller faces are harder to find, so the "farther" pose uses a bigger detector size and a lower threshold.
    function detOpts() {
        var far = POSES[st.poseIdx] === "farther";
        return new window.faceapi.TinyFaceDetectorOptions({ inputSize: far ? 512 : 320, scoreThreshold: far ? 0.35 : 0.5 });
    }

    function drawBox(box, good) {
        var ctx = overlay.getContext("2d");
        ctx.clearRect(0, 0, overlay.width, overlay.height);
        if (!box) return;
        ctx.lineWidth = 3;
        ctx.strokeStyle = good ? "#43d18a" : "#e9b44c";
        ctx.strokeRect(box.x, box.y, box.width, box.height);
    }

    async function tick() {
        if (!st.running) return;
        if (st.busy) { st.timer = setTimeout(tick, 80); return; }
        st.busy = true;

        try {
            var det = await window.faceapi
                .detectSingleFace(cam, detOpts())
                .withFaceLandmarks();
            await handleFrame(det);
        } catch (e) { /* skip this frame */ }

        st.busy = false;
        if (st.running) st.timer = setTimeout(tick, 90);
    }

    async function handleFrame(det) {
        var pose = POSES[st.poseIdx];
        var W = cam.videoWidth, H = cam.videoHeight;

        // overall time-out for one pose
        if (Date.now() - st.stepStart > 25000) {
            $("camSay").textContent = "Having trouble? Check the light and your position, then repeat the capture.";
            $("btnRetryFace").style.display = "";
        }

        if (!det) {
            st.hold = 0;
            drawBox(null);
            chip("chipFace", "bad", "No face found");
            chip("chipLight", "", "Lighting");
            $("camSay").textContent = "I cannot see your face. Look at the camera.";
            return;
        }

        var box = det.detection.box;
        var size = box.width / W;
        var pts = det.landmarks.positions;
        var ratio = (pts[30].x - pts[0].x) / (pts[16].x - pts[0].x);   // nose position across the face

        var inside = box.x >= 0 && box.y >= 0 && box.x + box.width <= W && box.y + box.height <= H;
        var fully = box.x >= W * 0.02 && box.y >= H * 0.02 && box.x + box.width <= W * 0.98 && box.y + box.height <= H * 0.98;

        var lum = brightness(box);
        var lightOk = lum >= 55 && lum <= 215;

        chip("chipFace", (fully ? "ok" : "bad"), fully ? "Whole face visible" : "Face cut off");
        chip("chipLight", (lightOk ? "ok" : "bad"), lum < 55 ? "Too dark" : (lum > 215 ? "Too bright" : "Lighting OK"));

        var ok = false, hint = SAY[pose];
        if (!lightOk) {
            hint = lum < 55 ? "It is too dark. Move to a brighter place." : "Too much light or glare. Avoid a window behind you.";
        } else if (pose === "straight") {
            ok = fully && ratio > 0.43 && ratio < 0.57 && size > 0.24 && size < 0.44;
            if (!fully) hint = "Keep your whole face inside the frame.";
            else if (size <= 0.24) hint = "Move a little closer, then look straight.";
            else if (size >= 0.44) hint = "Move a little back, then look straight.";
        } else if (pose === "left") {
            ok = inside && ratio >= 0.62;
        } else if (pose === "right") {
            ok = inside && ratio <= 0.38;
        } else if (pose === "closer") {
            // relative to the size of the face in the first (straight) capture
            var base1 = st.baseSize || 0.30;
            ok = inside && size >= Math.max(0.30, base1 * 1.2) && ratio > 0.36 && ratio < 0.64;
            if (!inside) hint = "Too close: keep your face inside the frame.";
        } else if (pose === "farther") {
            // "slightly farther" = noticeably smaller than the straight capture (about 15% or more)
            var base2 = st.baseSize || 0.30;
            ok = fully && size <= base2 * 0.85 && size >= 0.07 && ratio > 0.36 && ratio < 0.64;
            if (size < 0.07) hint = "A bit too far. Come back a little.";
            else if (size > base2 * 0.85) hint = "Move a little farther away from the camera.";
        }

        drawBox(box, ok);
        $("camSay").textContent = hint;

        if (!ok) { st.hold = 0; return; }

        st.hold++;
        if (st.hold < 5) return;     // hold the pose for a moment

        // capture this pose (face descriptor = 128 numbers)
        var full = await window.faceapi
            .detectSingleFace(cam, detOpts())
            .withFaceLandmarks()
            .withFaceDescriptor();

        if (!full) { st.hold = 0; return; }

        st.caps[pose] = Array.from(full.descriptor);
        if (pose === "straight") st.baseSize = size;
        st.hold = 0;
        st.stepStart = Date.now();

        var li = document.querySelector('#todo li[data-pose="' + pose + '"]');
        li.className = "done";
        li.querySelector("i").className = "bi bi-check-circle-fill";

        st.poseIdx++;
        if (st.poseIdx >= POSES.length) {
            st.running = false;
            await submitFace();
            return;
        }
        markCurrent();
        $("camSay").textContent = SAY[POSES[st.poseIdx]];
    }

    async function submitFace() {
        drawBox(null);
        setStage("face", true);
        $("camSay").textContent = "Comparing your face with the ID photo…";
        $("matchMsg").textContent = "Matching…";

        var res = await post("face", { caps: JSON.stringify(st.caps) });
        stopCamera();

        if (res.ok && res.match) {
            await openInfo();
            return;
        }

        if (res.locked) { showFailed(res.message); return; }

        // not matching / unclear: allow a retry
        var msg = res.message || res.error || "The face could not be verified.";
        notice("danger", msg + (res.tries_left !== undefined ? " (" + res.tries_left + " tries left)" : ""));
        $("matchMsg").textContent = "Face does not match / capture unclear. You can repeat the capture.";
        setStage("face");
        resetFaceUi();
        $("matchMsg").textContent = msg;
        $("camSay").textContent = "Press “Start camera” to repeat.";
    }

    $("btnCam").addEventListener("click", startCamera);

    $("btnRetryFace").addEventListener("click", function () {
        stopCamera();
        resetFaceUi();
        startCamera();
    });

    // ------------------------------------------------------------ 5. PERSONAL INFORMATION

    function calcAge(iso) {
        if (!iso) return "";
        var b = new Date(iso + "T00:00:00");
        if (isNaN(b)) return "";
        var t = new Date();
        var a = t.getFullYear() - b.getFullYear();
        var m = t.getMonth() - b.getMonth();
        if (m < 0 || (m === 0 && t.getDate() < b.getDate())) a--;
        return a >= 0 && a < 130 ? a : "";
    }

    $("fDob").addEventListener("input", function () { $("fAge").value = calcAge(this.value); });

    async function openInfo() {
        var res = await post("info");
        if (!res.ok) {
            notice("danger", res.error || "The details are not available yet.");
            return;
        }
        var f = res.fields;
        $("fType").value = f.id_type;
        $("fIdNo").value = f.id_number;
        $("fName").value = f.full_name;
        $("fDob").value = f.birth_date;
        $("fAge").value = f.age;
        $("fAddr").value = f.address || "";
        $("fConfirm").checked = false;
        setStage("info");
    }

    $("btnSubmit").addEventListener("click", async function () {
        notice("", "");
        if (!$("fConfirm").checked) {
            notice("warning", "Please confirm that the details are correct.");
            return;
        }
        this.disabled = true;

        var res = await post("submit", {
            full_name: $("fName").value,
            birth_date: $("fDob").value,
            address: $("fAddr").value,
            confirm: "1"
        });
        this.disabled = false;

        if (!res.ok) {
            notice("danger", res.error || "Verification could not be completed.");
            return;
        }

        var r = res.result;
        var rows = [
            ["Reference", r.reference],
            ["Status", r.status],
            ["Verified on", r.date],
            ["Name", r.name],
            ["Age", r.age],
            ["ID type", r.id_type],
            ["ID number", r.id_number]
        ];
        var dl = $("resultList");
        dl.innerHTML = "";
        rows.forEach(function (row) {
            var dt = document.createElement("dt");
            dt.className = "col-5 text-secondary fw-normal";
            dt.textContent = row[0];
            var dd = document.createElement("dd");
            dd.className = "col-7";
            dd.textContent = row[1];
            dl.appendChild(dt);
            dl.appendChild(dd);
        });

        notice("success", "Identity verified successfully. You are signed in.");
        $("btnOrder").href = res.redirect || HOME;
        setStage("done");
    });

    // ------------------------------------------------------------ cancel / start over

    document.querySelectorAll("[data-reset]").forEach(function (b) {
        b.addEventListener("click", async function () {
            stopCamera();
            await post("reset");
            st.file = null;
            $("idFile").value = "";
            $("idPreview").style.display = "none";
            $("btnScan").disabled = true;
            notice("", "");
            resetFaceUi();
            setStage("start");
        });
    });

    // ------------------------------------------------------------ resume after a page reload

    (async function init() {
        resetFaceUi();
        var s = await post("status");
        if (!s.ok) { setStage("start"); return; }

        if (s.type && TYPES[s.type]) {
            st.type = s.type;
            $("typeLabel").textContent = TYPES[s.type];
        }

        switch (s.stage) {
            case "upload":
                setStage("upload");
                break;
            case "scan":
                notice("info", "Please select your ID photo again to continue.");
                setStage("upload");
                break;
            case "face":
                setStage("face");
                break;
            case "info":
                await openInfo();
                break;
            case "done":
                window.location.href = HOME;
                break;
            case "failed":
                showFailed("This verification was stopped earlier. You can start over.");
                break;
            default:
                setStage("start");
        }
    })();
})();