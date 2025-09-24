<?php
session_start();

if (!isset($_SESSION['loggedin'])) {
    header('Location: index.php'); // Redirect to the new login page
    exit;
}

// --- START: Server-side video loading logic ---
$videoUrl = '';
$videoName = '';
$videoId = null;

// 1. Determine the video ID to load
if (isset($_GET['video_id'])) {
    $videoId = $_GET['video_id'];
    $_SESSION['last_video_id'] = $videoId; // Remember this video for subsequent refreshes
} elseif (isset($_SESSION['last_video_id'])) {
    $videoId = $_SESSION['last_video_id']; // Fallback to the last viewed video
}

// 2. If no video is selected/known yet, create a draft capture so users can start adding data immediately
if (!$videoId) {
    try {
        $conn = require 'db.php';
        if ($conn) {
            $draftName = 'Untitled Capture ' . date('Y-m-d H:i:s');
            $userId = $_SESSION['id'] ?? $_SESSION['user_id'] ?? null;
            if ($userId) {
                $stmt = $conn->prepare("INSERT INTO videos (name, user_id, video_path, file_size, created_at) VALUES (?, ?, NULL, NULL, NOW())");
                if ($stmt) { $stmt->bind_param("si", $draftName, $userId); }
            } else {
                $stmt = $conn->prepare("INSERT INTO videos (name, video_path, file_size, created_at) VALUES (?, NULL, NULL, NOW())");
                if ($stmt) { $stmt->bind_param("s", $draftName); }
            }
            if ($stmt && $stmt->execute()) {
                $videoId = $conn->insert_id;
                $_SESSION['last_video_id'] = $videoId;
                $videoName = $draftName;
            }
            if ($stmt) { $stmt->close(); }
            $conn->close();
        }
    } catch (Throwable $e) {
        // Do not block the page if draft creation fails
    }
}

// 3. If we have a video ID, fetch its details from the DB (scoped to the current user)
if ($videoId) {
    $conn = require 'db.php';
    if ($conn) {
        $userId = $_SESSION['id'] ?? $_SESSION['user_id'] ?? null;
        $stmt = $conn->prepare("SELECT name, video_path, file_size FROM videos WHERE id = ? AND user_id = ?");
        $stmt->bind_param("ii", $videoId, $userId);
        $stmt->execute();
        $result = $stmt->get_result();
        if ($video = $result->fetch_assoc()) {
            // A video is considered playable if it has a path or a size
            if (!empty($video['video_path']) || !empty($video['file_size'])) {
                $videoUrl = "get_video_file.php?video_id=" . $videoId . "&t=" . time(); // Cache-busting timestamp
                $videoName = $video['name'];
            }
        }
        $stmt->close();
        $conn->close();
    }
}
// --- END: Server-side video loading logic ---
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Video Upload and Details</title>
    <link rel="stylesheet" href="style.css">
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@24,400,0,0" />
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Roboto:wght@300;400;500;700&display=swap">
    <link rel="stylesheet" href="https://cdn.plyr.io/3.7.8/plyr.css" />
</head>
<body data-video-id="<?= htmlspecialchars($videoId ?? '') ?>" data-video-name="<?= htmlspecialchars($videoName ?? '') ?>">
    <?php include 'header.php'; ?>
    <main class="container content-main-container">
        <div class="main-content-wrapper" style="display: flex; flex-direction: column; gap: 0;">
            <!-- Upload Video Heading & Toolbar Container -->
            <div class="page-heading-container" style="display: flex; justify-content: space-between; align-items: center; padding: 0 25px; margin-bottom: 15px;">
                <h2 id="pageUploadHeading" style="margin: 0; padding: 0;">Upload Video</h2>
                <!-- The copy/path bar will be inserted here by script.js -->
            </div>
            
            <!-- Sticky Video Player Section -->
            <div class="sticky-video-player">
                <section class="dashboard-content" style="display: flex; flex-direction: row; gap: 0; align-items: flex-start;">
                    <div class="video-player-card card" style="padding-bottom: 0; padding-left: 25px; padding-right: 25px; flex: 1.5;">
                        <div class="sticky-header">
                            <div style="display: flex; flex-direction: row; gap: 8px; align-items: stretch; height: 280px;">
                                        <div class="upload-interface-wrapper" style="flex: 1; display: flex; flex-direction: column; justify-content: center; align-items: center; border: 2px dashed #007bff; border-radius: 8px; padding: 15px; background-color: #f8f9fa; box-sizing: border-box;">
                                            
                                            <!-- Upload Tabs -->
                                            <div class="upload-tabs" style="border-bottom: 1px solid #ddd; margin-bottom: 15px; width: 100%; box-sizing: border-box; display: flex;">
                                                <button class="tab-link active" onclick="openUploadTab(event, 'tabFileUpload')" style="background: none; border: none; padding: 8px 12px; cursor: pointer; border-bottom: 2px solid #007bff; color: #007bff; font-weight: 500; flex: 1; text-align: center; box-sizing: border-box;">Upload File</button>
                                                <button class="tab-link" onclick="openUploadTab(event, 'tabOneDrive')" style="background: none; border: none; padding: 8px 12px; cursor: pointer; color: #007bff; flex: 1; text-align: center; box-sizing: border-box;">From OneDrive Link</button>
                                            </div>

                                            <!-- File Upload Tab -->
                                            <div id="tabFileUpload" class="tab-content" style="display: block; width: 100%; box-sizing: border-box; overflow: hidden;">
                                                <form class="uploadForm" enctype="multipart/form-data" style="width: 100%; box-sizing: border-box;">
                                                    <div class="form-group" style="margin-bottom: 10px; box-sizing: border-box;">
                                                        <label for="video" style="display: block; margin-bottom: 3px; font-weight: 500; font-size: 0.9em;">Video File</label>
                                                        <input type="file" name="video" accept="video/*" required style="width: 100%; padding: 6px; border: 1px solid #ddd; border-radius: 4px; box-sizing: border-box; font-size: 0.9em;">
                                                    </div>
                                                    <button type="submit" class="btn-primary" style="width: 100%; padding: 8px; box-sizing: border-box; font-size: 0.9em;">Upload Video</button>
                                                    <div class="uploadProgress progress-bar" style="display:none; margin-top: 8px; box-sizing: border-box;">
                                                        <div class="progress"></div>
                                                    </div>
                                                    <div class="uploadMessage" style="margin-top: 8px; box-sizing: border-box; font-size: 0.85em;"></div>
                                                </form>
                                            </div>

                                            <!-- OneDrive Tab -->
                                            <div id="tabOneDrive" class="tab-content" style="display: none; width: 100%; box-sizing: border-box; overflow: hidden;">
                                                <form id="oneDriveForm" style="width: 100%; box-sizing: border-box;">
                                                    <div class="form-group" style="margin-bottom: 10px; box-sizing: border-box;">
                                                        <label for="oneDriveUrl" style="display: block; margin-bottom: 3px; font-weight: 500; font-size: 0.9em;">Paste Link</label>
                                                        <textarea id="oneDriveUrl" name="oneDriveUrl" class="form-control" rows="2" placeholder="Paste Link here" required style="width: 100%; padding: 6px; border: 1px solid #ddd; border-radius: 4px; resize: vertical; box-sizing: border-box; font-size: 0.9em; word-wrap: break-word; overflow-wrap: break-word;"></textarea>
                                                    </div>
                                                    <button type="button" class="btn-primary" id="oneDriveImportBtn" style="width: 100%; padding: 8px; box-sizing: border-box; font-size: 0.9em;">Import Video</button>
                                                    <div id="oneDriveProgress" class="progress-bar" style="display:none; margin-top: 8px; box-sizing: border-box;">
                                                        <div class="progress" style="width:0%"></div>
                                                    </div>
                                                </form>
                                                <div id="oneDriveMessage" style="margin-top: 8px; word-wrap: break-word; overflow-wrap: break-word; box-sizing: border-box; font-size: 0.85em;"></div>
                                            </div>
                                        </div>
                        
                        <!-- Possible Improvements Section -->
                        <div class="card possible-improvements-card" style="flex: 1; min-width: 350px; max-width: none; display: flex; flex-direction: column;">
                            <div class="improvements-header">
                                <h2 id="improvementsHeading" style="color: #333; font-size: 1.1em; margin: 0; padding: 0; display: block; visibility: visible;">Possible Improvements</h2>
                                <div class="improvements-actions">
                                    <button id="addRowBenefitsBtn" class="icon-btn" title="Add Row">
                                        <span class="material-symbols-outlined">add</span>
                                    </button>
                                    <button id="saveAllBenefitsBtn" class="icon-btn" title="Save All">
                                        <span class="material-symbols-outlined">check</span>
                                    </button>
                                </div>
                            </div>
                            <table class="improvements-table improvements-table-header">
                                <thead>
                                    <tr>
                                        <th style="width:12%;">Id</th>
                                        <th style="width:18%;">Cycle #</th>
                                        <th style="width:35%;">Improvement</th>
                                        <th style="width:22%;">Benefit</th>
                                        <th style="width:13%;">Actions</th>
                                    </tr>
                                </thead>
                            </table>
                            <div class="improvements-table-container" style="flex-grow: 1; overflow-y: auto;">
                                <table class="improvements-table improvements-table-body">
                                    <tbody id="improvementsTableBody">
                                        <!-- Dynamic rows go here -->
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>
            </section>
            </div>


            <!-- Sticky Video Details Table Header -->
            <div class="sticky-video-details-header">
                <div class="video-details-table-header-sticky">
                    <table class="video-details-table-header-only">
                         <colgroup>
                             <col style="width:4%">
                             <col style="width:8%">
                             <col style="width:24%">
                             <col style="width:8%">
                             <col style="width:8%">
                             <col style="width:6%">
                             <col style="width:16%" class="time-col">
                             <col style="width:16%" class="time-col">
                         </colgroup>
                         <thead>
                             <tr>
                                 <th style="width: 4%;">ID</th>
                                 <th style="width: 8%;">Operator</th>
                                 <th style="width: 24%;">Description</th>
                                 <th style="width: 8%;">Type</th>
                                 <th style="width: 8%;">Activity Type</th>
                                 <th style="width: 6%;">Actions</th>
                                 <th style="width: 16%;" class="time-col">Start Time</th>
                                 <th style="width: 16%;" class="time-col">End Time</th>
                             </tr>
                         </thead>
                    </table>
                </div>
            </div>

            <!-- Scrollable Video Details Content -->
            <section id="videoDetailsSection" class="video-details-section" style="width: 100%; margin-top: 0;">
                <div class="video-details-table-container" style="overflow-x: hidden;">
                    <table class="video-details-table">
                         <colgroup>
                             <col style="width:4%">
                             <col style="width:8%">
                             <col style="width:24%">
                             <col style="width:8%">
                             <col style="width:8%">
                             <col style="width:6%">
                             <col style="width:16%">
                             <col style="width:16%">
                         </colgroup>
                         <tbody id="detailsTableBody">
                            <!-- Rows will be added here dynamically -->
                        </tbody>
                    </table>
                </div>
                <div class="save-details-button-container">
                    <button id="addRowBtn" class="btn-primary btn-small" title="Add Row">
                        <span class="material-symbols-outlined">add</span>
                    </button>
                    <button id="saveAllDetailsBtn" class="btn-primary btn-small" style="margin-left: 10px;" title="Save All Details">
                        <span class="material-symbols-outlined">check</span>
                    </button>
                </div>
            </section>
            
            <!-- Azure Connection Section (moved below Video Details) -->
            <section class="dashboard-content" style="padding: 0 25px; margin-top: 15px;">
                <div class="card" style="padding: 16px;">
                    <div style="display:flex; align-items:center; justify-content: space-between;">
                        <h2 style="margin: 0; font-size: 1.1em;">Azure Connection</h2>
                        <div id="azureStatusBadge" style="font-size: 0.85em; color: #666;">Loading status...</div>
                    </div>
                    <div style="display:flex; gap:8px; margin-top: 12px; flex-wrap: wrap;">
                        <button id="btnAuthorizeAzure" class="btn-primary" style="background:#198754;">Authorize</button>
                        <button id="btnDisconnectAzure" class="btn-primary" style="background:#dc3545;">Disconnect</button>
                    </div>

                    <div id="azureStatusArea" style="margin-top:10px; font-size:0.9em; color:#333;"></div>
                </div>
            </section>
            </section>
        </div>
    </main>

    <!-- Upload and Details Modal -->
    <div id="uploadModal" class="modal">
        <div class="modal-content">
            <span class="close" id="closeUploadModal">&times;</span>
            <h2>Upload Video</h2>

            <div class="upload-tabs" style="border-bottom: 1px solid #ddd; margin-bottom: 12px;">
                <button class="tab-link active" onclick="openUploadTab(event, 'tabFileUpload')" style="background: none; border: none; padding: 10px 12px; cursor: pointer; border-bottom: 2px solid #007bff; color: #007bff; font-weight: 500;">Upload File</button>
                <button class="tab-link" onclick="openUploadTab(event, 'tabOneDrive')" style="background: none; border: none; padding: 10px 12px; cursor: pointer; color: #007bff;">From OneDrive Link</button>
            </div>

            <div id="tabFileUpload" class="tab-content" style="display: block;">
                <form class="uploadForm" enctype="multipart/form-data">
                    <div class="form-group">
                        <label for="video">Video File</label>
                        <input type="file" name="video" accept="video/*" required>
                    </div>
                    <button type="submit" class="btn-primary">Upload</button>
                    <div class="uploadProgress progress-bar" style="display:none;">
                        <div class="progress"></div>
                    </div>
                    <div class="uploadMessage"></div>
                </form>
            </div>

            <div id="tabOneDrive" class="tab-content" style="display: none;">
                <form id="oneDriveForm">
                    <div class="form-group">
                        <label for="oneDriveUrl">Paste Link</label>
                        <textarea id="oneDriveUrl" name="oneDriveUrl" class="form-control" rows="4" placeholder="Paste Link here" required></textarea>
                        <small class="form-text text-muted">You can paste either a OneDrive share link or the embed code from SharePoint</small>
                    </div>
                    <button type="button" class="btn-primary" id="oneDriveImportBtn">Import Video</button>
                    <div id="oneDriveProgress" class="progress-bar" style="display:none; margin-top: 8px;">
                        <div class="progress" style="width:0%"></div>
                    </div>
                </form>
                <div id="oneDriveMessage" style="margin-top: 8px;"></div>
            </div>
        </div>
    </div>

    <!-- OneDrive Import Progress Modal -->
    <div id="oneDriveProgressModal" class="modal" style="display:none;">
        <div class="modal-content">
            <h3 style="margin-top:0;">Importing from OneDrive...</h3>
            <div class="progress-bar" id="oneDriveProgressModalBar" style="margin-top: 8px;">
                <div class="progress" style="width:0%"></div>
            </div>
            <div id="oneDriveProgressText" style="margin-top: 8px; font-size: 0.9em;">Starting download...</div>
        </div>
    </div>
    <?php include 'footer.php'; ?>
    <script src="https://cdn.plyr.io/3.7.8/plyr.js"></script>
    <script>
    function openUploadTab(evt, tabId) {
        var i, contents, links;
        contents = document.getElementsByClassName('tab-content');
        for (i = 0; i < contents.length; i++) contents[i].style.display = 'none';
        links = document.getElementsByClassName('tab-link');
        for (i = 0; i < links.length; i++) links[i].style.borderBottom = '2px solid transparent';
        document.getElementById(tabId).style.display = 'block';
        evt.currentTarget.style.borderBottom = '2px solid #007bff';
        // sync capture name between tabs if present
        var src = document.getElementById('videoCaptureNameDisplay');
        var dst = document.getElementById('videoCaptureNameDisplayOneDrive');
        if (src && dst) dst.textContent = src.textContent;
    }
    </script>
    <script>
    // Azure Connection UI Logic
    (function(){
        const $ = (id) => document.getElementById(id);
        const badge = $('azureStatusBadge');
        const statusArea = $('azureStatusArea');
        // Settings fields removed; configuration managed in database.

        function setBadge(text, color){
            if (!badge) return;
            badge.textContent = text;
            badge.style.color = color || '#666';
        }

        function setStatus(html){
            if (!statusArea) return;
            statusArea.innerHTML = html;
        }

        // loadSettings removed.

        function loadStatus(){
            fetch('graph_status.php')
                .then(r=>r.json())
                .then(js=>{
                    if (!js.success) throw new Error('Status API failed');
                    const d = js.status.delegated || {};
                    const now = Math.floor(Date.now()/1000);
                    const connected = !!d.has_access_token && (!d.expires_at || now < d.expires_at);
                    if (connected){
                        const exp = d.expires_at ? new Date(d.expires_at*1000).toLocaleString() : 'unknown';
                        setBadge('Connected (expires: ' + exp + ')', '#198754');
                    } else {
                        setBadge('Not connected', '#dc3545');
                    }
                })
                .catch(err=>{
                    console.error('Azure status failed:', err);
                    setBadge('Status unavailable', '#6c757d');
                });
        }

        function openPopup(url, name='azureAuth', w=900, h=700){
            const left = window.screenX + Math.max(0, (window.outerWidth - w) / 2);
            const top  = window.screenY + Math.max(0, (window.outerHeight - h) / 2);
            const features = `width=${w},height=${h},left=${left},top=${top}`;
            let p = window.open(url, name, features);
            if (!p) alert('Popup blocked. Please allow popups for this site.');
            return p;
        }

        function startAuthFlow(){
            const pop = openPopup('auth_start.php');
            // Poll for status
            let tries = 0; const max = 60; // ~60 * 1s = 1 minute
            const t = setInterval(()=>{
                tries++;
                loadStatus();
                if (tries >= max || (pop && pop.closed)){
                    clearInterval(t);
                }
            }, 1000);
        }

        // Admin consent flow not exposed in UI; function removed.

        // saveSettings removed.

        function disconnect(){
            fetch('clear_graph_tokens.php')
                .then(r=>r.json())
                .then(_=>{ loadStatus(); })
                .catch(_=>{ loadStatus(); });
        }

        // Wire buttons if present
        const btnAuth = $('btnAuthorizeAzure');
        const btnDisc = $('btnDisconnectAzure');
        if (btnAuth) btnAuth.addEventListener('click', startAuthFlow);
        if (btnDisc) btnDisc.addEventListener('click', disconnect);

        // Initial
        setBadge('Loading status...', '#6c757d');
        loadStatus();
    })();
    </script>
    <script src="script.js?v=1.4"></script>
    <script src="search.js"></script>
</html>