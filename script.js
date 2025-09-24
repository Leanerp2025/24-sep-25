document.addEventListener('DOMContentLoaded', function () {
    console.log('DOMContentLoaded fired. Initializing script.js...');
    const baseURL = window.location.origin + '/videocapture/';
    // Parse URL parameters for immediate video playback
    const urlParams = new URLSearchParams(window.location.search);
    const initialVideoId = urlParams.get('video_id');
    // video_path parameter removed since we no longer store video paths
    const initialVideoName = urlParams.get('video_name');
    console.log('initialVideoId:', initialVideoId, 'initialVideoName:', initialVideoName);

    const videoPlayer = document.getElementById('videoPlayer');
    window.player = new Plyr(videoPlayer); // Initialize Plyr and make it global
    const nowPlayingInfo = null;

    let currentVideoId = null; // To store the ID of the currently playing video
    // Helper: resolve a usable video ID from multiple sources
    function resolveCurrentVideoId() {
        if (currentVideoId) return currentVideoId;
        // 1) From body dataset (server-provided)
        const bodyVid = (document.body && document.body.dataset) ? (document.body.dataset.videoId || '') : '';
        if (bodyVid && bodyVid.trim() !== '') return bodyVid.trim();
        // 2) From URL parameter
        const urlParams2 = new URLSearchParams(window.location.search);
        const urlVid = urlParams2.get('video_id');
        if (urlVid && urlVid.trim() !== '') return urlVid.trim();
        // 3) From localStorage
        try {
            const storedId = localStorage.getItem('lastVideoId');
            if (storedId) return storedId;
        } catch (e) {}
        return null;
    }
    let lastDetailsData = null; // To store the last fetched video details
    let isOneDriveImportInProgress = false; // Prevent multiple OneDrive imports
    let hasReturnedToUpload = false; // Guard to avoid multiple returns to upload interface
    let currentTempVideoPath = null; // Store latest temp path from OneDrive download
    let currentOneDriveUrl = null;   // Store current OneDrive link for copy
    let isDeleteInProgress = false;  // Prevent multiple delete clicks and speed up UX

    // Render disabled Temp Path bar initially
    updateTempPathCopyBar();
    // Initialize OneDrive link scoped to the current video
    (async function initOneDriveLink() {
        try {
            const vid = resolveCurrentVideoId();
            if (!vid) return;
            // Prefer server-side per-video link
            const res = await fetch('manage_onedrive_links.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'get_by_video_id', video_id: parseInt(vid, 10) || vid })
            });
            const txt = await res.text();
            let data = null;
            try { data = JSON.parse(txt); } catch (e) { data = null; }
            if (data && data.success && data.link && data.link.onedrive_url) {
                currentOneDriveUrl = data.link.onedrive_url;
            } else {
                // Fallback to per-video localStorage; legacy global as last resort
                const perKey = `lastOneDriveLink:${vid}`;
                const lastLink = localStorage.getItem(perKey) || localStorage.getItem('lastOneDriveLink');
                if (lastLink && String(lastLink).trim() !== '') {
                    currentOneDriveUrl = lastLink;
                }
            }
            updateTempPathCopyBar();
        } catch (e) {
            // ignore
        }
    })();

    // Function to switch between upload interface and video player
    function switchToVideoPlayer(videoId, videoName) {
        // Reset the guard when moving to player
        hasReturnedToUpload = false;
        const uploadInterfaceWrapper = document.querySelector('.upload-interface-wrapper');
        
        const topHeading = document.getElementById('pageUploadHeading');
        if (topHeading) {
            topHeading.textContent = videoName || 'Video Player';
        }

        if (uploadInterfaceWrapper) {
            // Transform the container to be the video player
            uploadInterfaceWrapper.style.cssText = 'flex: 1; display: flex; padding: 0; border: 0; background-color: #000; border-radius: 8px; position: relative;';
            
            // Replace content with the video element
            uploadInterfaceWrapper.innerHTML = `
                <video id="videoPlayer" controls style="width: 100%; height: 100%; object-fit: contain;">
                    <source id="videoSource" src="get_video_file.php?video_id=${videoId}&t=${Date.now()}">
                    Your browser does not support the video tag.
                </video>
                <button id="deleteVideoBtn" style="position: absolute; top: 10px; right: 10px; background: #dc3545; color: white; border: none; padding: 8px; border-radius: 50%; cursor: pointer; font-size: 0.8em; z-index: 9999; width: 32px; height: 32px; display: flex; align-items: center; justify-content: center;" title="Delete Video">
                    <span class="material-symbols-outlined" style="font-size: 18px;">close</span>
                </button>
            `;
            
            // Reinitialize Plyr for the new video element
            const newVideoPlayer = document.getElementById('videoPlayer');
            if (newVideoPlayer) {
                if (window.player) {
                    try { window.player.destroy(); } catch (e) {}
                }
                window.player = new Plyr(newVideoPlayer);
            }
            
            // Add event listener for the delete video button
            const deleteVideoBtn = document.getElementById('deleteVideoBtn');
            if (deleteVideoBtn) {
                deleteVideoBtn.addEventListener('click', () => {
                    deleteVideo(videoId || currentVideoId || null);
                });
            }
        }
    }
    
    // Helper: guess MIME type from a filename
    function guessMimeFromFilename(name) {
        try {
            const ext = String(name || '').split('.').pop().toLowerCase();
            switch (ext) {
                case 'mp4': return 'video/mp4';
                case 'webm': return 'video/webm';
                case 'ogg':
                case 'ogv': return 'video/ogg';
                case 'avi': return 'video/x-msvideo';
                case 'mov': return 'video/quicktime';
                case 'wmv': return 'video/x-ms-wmv';
                case 'flv': return 'video/x-flv';
                case 'mkv': return 'video/x-matroska';
                case 'm4v': return 'video/x-m4v';
                case '3gp': return 'video/3gpp';
                default: return 'video/mp4';
            }
        } catch (_) {
            return 'video/mp4';
        }
    }

    
    // Function to delete video file only (preserve data)
    function deleteVideo(videoId) {
        if (isDeleteInProgress) { return; }
        console.log('Attempting to delete video file with ID:', videoId);
        console.log('Type of videoId:', typeof videoId);
        console.log('Current videoId from global:', currentVideoId);

        // Resolve videoId robustly if missing
        if (!videoId || videoId === null || videoId === undefined || String(videoId).trim() === '') {
            if (currentVideoId && String(currentVideoId).trim() !== '') {
                videoId = currentVideoId;
            } else {
                const resolved = resolveCurrentVideoId();
                if (resolved) {
                    videoId = resolved;
                } else {
                    const bodyVid = (document.body && document.body.dataset) ? (document.body.dataset.videoId || '') : '';
                    if (bodyVid && bodyVid.trim() !== '') {
                        videoId = bodyVid.trim();
                    } else {
                        try {
                            const storedId = localStorage.getItem('lastVideoId');
                            if (storedId) videoId = storedId;
                        } catch (e) {}
                    }
                }
            }
            console.log('Resolved videoId for deletion:', videoId);
        }

        if (!videoId) {
            alert('No video ID available for deletion');
            return;
        }

        if (!confirm('Are you sure you want to delete this video file? The video details and improvements will be preserved.')) {
            return;
        }

        isDeleteInProgress = true;
        const btn = document.getElementById('deleteVideoBtn');
        if (btn) {
            btn.disabled = true;
            btn.style.opacity = '0.7';
            btn.innerHTML = '<span class="material-symbols-outlined" style="font-size: 18px;">hourglass_empty</span>';
        }

        // Fire-and-forget delete request; do not await. keepalive allows it to finish on navigation.
        try {
            fetch('delete_video_file.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ video_id: videoId }),
                keepalive: true
            }).catch(() => {});
        } catch (_) {}

        // Immediate UI cleanup and fast return to upload interface
        try { localStorage.removeItem('lastVideoId'); } catch(e) {}
        try { localStorage.removeItem('lastVideoName'); } catch(e) {}
        currentVideoId = null;
        currentTempVideoPath = null;
        updateTempPathCopyBar();
        if (!hasReturnedToUpload) {
            hasReturnedToUpload = true;
            switchToUploadInterface();
        }
    }
    
    
    // Function to perform video cleanup and return to upload interface
    function performVideoCleanup() {
        console.log('Performing video cleanup...');
        
        // Clear localStorage
        localStorage.removeItem('lastVideoId');
        localStorage.removeItem('lastVideoName');
        
        // Clear any video player
        if (window.player) {
            try {
                window.player.destroy();
                window.player = null;
            } catch (e) {
                console.log('Error destroying player:', e);
            }
        }
        
        // Switch back to upload interface (only once)
        if (!hasReturnedToUpload) {
            hasReturnedToUpload = true;
            switchToUploadInterface();
        }
        
        console.log('Video cleanup completed, returned to upload interface');
        alert('Video deleted successfully!');
        // Also clear temp path indicator
        currentTempVideoPath = null;
        updateTempPathCopyBar();
    }
    
    // Simple function to clear video and return to upload interface (fallback)
    function clearVideoAndReturnToUpload() {
        console.log('Clearing video and returning to upload interface...');
        performVideoCleanup();
    }
    
    // Function to switch back to the original upload interface (server-rendered)
    function switchToUploadInterface() {
        // Build a clean URL without query params to ensure fresh upload UI
        const cleanUrl = window.location.origin + window.location.pathname;
        // Use replace so the back button does not return to the player state
        window.location.replace(cleanUrl);
    }
    
    // Function to attach upload event listeners
    function attachUploadEventListeners() {
        // Reattach upload form listener
        /*
        const uploadForm = document.getElementById('uploadForm');
        if (uploadForm) {
            uploadForm.addEventListener('submit', function(e) {
                e.preventDefault();
                if (!currentVideoId) {
                    alert('Please select a video capture first.');
                    return;
                }

                const fileInput = document.getElementById('video');
                if (!fileInput || fileInput.files.length === 0) {
                    alert('Please choose a video file.');
                    return;
                }

                const formData = new FormData();
                formData.append('video_id', currentVideoId);
                formData.append('video', fileInput.files[0]);

                fetch('upload_existing_video.php', {
                    method: 'POST',
                    body: formData
                })
                .then(r => r.json())
                .then(data => {
                    console.log('Upload response:', data);
                    if (data && data.success) {
                        alert('Video uploaded successfully!');
                        
                        // Switch to video player and load video details
                        if (currentVideoId) {
                            const videoName = document.getElementById('videoCaptureNameDisplay').textContent;
                            switchToVideoPlayer(currentVideoId, videoName);
                            loadVideoAndDetails(currentVideoId, videoName, false);
                        }
                    } else {
                        alert('Upload failed: ' + (data.error || 'Unknown error'));
                    }
                })
                .catch(err => {
                    console.error('Upload error:', err);
                    alert('An error occurred during upload: ' + err.message);
                });
            });
        }
        */
        
        // Attach refresh links button listener
        const refreshLinksBtn = document.getElementById('refreshLinksBtn');
        if (refreshLinksBtn) {
            refreshLinksBtn.addEventListener('click', function() {
                loadSavedOneDriveLinks();
            });
        }
        
        // Reattach OneDrive import listener
        const oneDriveImportBtn = document.getElementById('oneDriveImportBtn');
        if (oneDriveImportBtn) {
            oneDriveImportBtn.addEventListener('click', function() {
                const oneDriveUrl = document.getElementById('oneDriveUrl').value;
                
                // Get video ID from URL parameters or currentVideoId
                let videoId = currentVideoId || initialVideoId;
                
                if (!videoId) {
                    alert('Please select a video capture first.');
                    return;
                }
                if (!oneDriveUrl) {
                    alert('Please enter a OneDrive share link.');
                    return;
                }

                // Show progress bar and disable button
                showOneDriveProgress('Initializing...', 10);
                oneDriveImportBtn.disabled = true;
                oneDriveImportBtn.textContent = 'Processing...';

                // Process the input - could be URL or embed code
                let processedData = oneDriveUrl.trim();
                let embedCode = '';
                let videoNameFromTitle = '';
                
                // Check if it's an embed code (contains iframe)
                if (processedData.includes('<iframe') && processedData.includes('embed')) {
                    embedCode = processedData;
                    // Extract src URL from embed code
                    const srcMatch = processedData.match(/src="([^"]+)"/);
                    if (srcMatch) {
                        processedData = srcMatch[1];
                        console.log('Extracted URL from embed code:', processedData);
                    }
                    const titleMatch = embedCode.match(/title="([^"]+)"/);
                    if (titleMatch && titleMatch[1]) {
                        videoNameFromTitle = titleMatch[1];
                        const lastDotIndex = videoNameFromTitle.lastIndexOf('.');
                        if (lastDotIndex > 0) {
                            videoNameFromTitle = videoNameFromTitle.substring(0, lastDotIndex);
                        }
                    }
                }
                
                const videoName = videoNameFromTitle || getFileNameFromUrl(processedData);
                // Track the OneDrive URL for copy; update UI immediately
                currentOneDriveUrl = processedData;
                try {
                    const vidKey = resolveCurrentVideoId();
                    if (vidKey) { localStorage.setItem(`lastOneDriveLink:${vidKey}`, currentOneDriveUrl); }
                } catch (_) {}
                updateTempPathCopyBar();

                // Update progress
                showOneDriveProgress('Processing URL...', 20);

                // helper: perform API call
                const callDownloadApi = (cookieStr = '') => {
                    showOneDriveProgress('Downloading video...', 40);
                    return fetch('graph_download_share.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        video_id: videoId,
                        share_url: processedData
                    })
                })
                .then(async (r) => {
                    const text = await r.text();
                    try {
                        return JSON.parse(text);
                    } catch (e) {
                        console.error('OneDrive download API returned non-JSON:', text);
                        return { success: false, error: 'Invalid server response', raw: text, status: r.status };
                    }
                });
                };

                let oneDriveAuthPopup = null;
                let retryCount = 0;
                const maxRetries = 6; // ~30s if 5s between

                const handleSuccess = (data) => {
                    showOneDriveProgress('Finalizing...', 90);
                    
                    // Save OneDrive link to database for future reference, include temp path
                    saveOneDriveLink(videoId, processedData, embedCode, videoName, data && data.temp_video_url ? data.temp_video_url : null);
                    
                    // If backend provided a saved_path, persist it immediately
                    if (data && data.saved_path) {
                        persistSavedPath(videoId, data.saved_path, data.saved_size);
                    }

                    // The backend downloaded the file, now play it with Plyr
                    switchToVideoPlayer(videoId, videoName);
                    if (window.player) {
                            window.player.source = {
                                 type: 'video',
                                 sources: [{ src: 'serve_video_improved.php?file=' + encodeURIComponent(data.temp_video_url), type: 'video/mp4' }],
                            };
                    }
                    // Update the Temp Path bar for verification
                    currentTempVideoPath = (data && data.temp_video_url) ? data.temp_video_url : null;
                    updateTempPathCopyBar();
                    if (oneDriveAuthPopup && !oneDriveAuthPopup.closed) {
                        try { oneDriveAuthPopup.close(); } catch (_) {}
                    }
                    
                    // Complete progress and reset UI
                    showOneDriveProgress('Complete!', 100);
                    setTimeout(() => {
                        hideOneDriveProgress();
                        resetOneDriveButton();
                    }, 1500);
                    
                    alert('OneDrive video downloaded and ready to play!');
                    loadVideoAndDetails(videoId, videoName, false);
                };

                const handleAuthRequired = () => {
                    // Open a popup for user to log in to SharePoint/OneDrive
                    if (!oneDriveAuthPopup || oneDriveAuthPopup.closed) {
                        try {
                            oneDriveAuthPopup = window.open(processedData, 'onedriveLogin', 'width=900,height=700');
                            if (!oneDriveAuthPopup) {
                                alert('Popup blocked. Please allow popups for this site and try again.');
                                return;
                            }
                        } catch (e) {
                            console.warn('Popup blocked:', e);
                            alert('Popup blocked. Please allow popups for this site and try again.');
                            return;
                        }
                        alert('A login window was opened. Please sign in to OneDrive/SharePoint, then we\'ll retry automatically.');
                    }

                    // Function to extract OneDrive auth cookies
                    function extractOneDriveCookies() {
                        try {
                            if (oneDriveAuthPopup && !oneDriveAuthPopup.closed) {
                                // Try to access cookies
                                try {
                                    // Direct access might be blocked by CORS
                                    return oneDriveAuthPopup.document.cookie;
                                } catch (e) {
                                    // If direct access fails, ask the user to copy cookies
                                    oneDriveAuthPopup.focus();
                                    return '';
                                }
                            }
                        } catch (e) {
                            console.warn("Couldn't access popup cookies:", e);
                        }
                        return '';
                    }

                    // Retry after a short delay
                    const retry = () => {
                        retryCount++;
                        const cookieStr = extractOneDriveCookies();
                        
                        callDownloadApi(cookieStr)
                            .then(res => {
                                if (res && res.success) {
                                    handleSuccess(res);
                                } else if (retryCount < maxRetries && res && res.auth_needed) {
                                    setTimeout(retry, 5000);
                                } else {
                                    const extra = res && res.raw ? ('\nDetails: ' + String(res.raw).slice(0,200)) : '';
                                    console.log('Failed to process OneDrive video after login attempts: ' + (res && res.error ? res.error : 'Unknown error'));
                                    
                                    // Try direct streaming as fallback
                                    if (oneDriveAuthPopup && !oneDriveAuthPopup.closed) {
                                        try {
                                            // Try to find a direct video URL in the popup
                                            const tryDirectAccess = () => {
                                                try {
                                                    // Focus the popup window and get its current URL
                                                    oneDriveAuthPopup.focus();
                                                    
                                                    // Look for video elements in the popup window
                                                    const videoElements = oneDriveAuthPopup.document.querySelectorAll('video');
                                                    
                                                    if (videoElements && videoElements.length > 0) {
                                                        // Get the source URL from the first video element
                                                        let directVideoUrl = '';
                                                        
                                                        // First try src attribute
                                                        for (let i = 0; i < videoElements.length; i++) {
                                                            if (videoElements[i].src) {
                                                                directVideoUrl = videoElements[i].src;
                                                                break;
                                                            }
                                                            // Try source elements
                                                            const sources = videoElements[i].querySelectorAll('source');
                                                            if (sources && sources.length > 0) {
                                                                for (let j = 0; j < sources.length; j++) {
                                                                    if (sources[j].src) {
                                                                        directVideoUrl = sources[j].src;
                                                                        break;
                                                                    }
                                                                }
                                                            }
                                                        }
                                                        
                                                        if (directVideoUrl) {
                                                            // We found a direct video URL, download it to the temp folder
                                                            alert('OneDrive video found! Downloading to server...');
                                                            // Track the link for copy
                                                            currentOneDriveUrl = directVideoUrl;
                                                            try {
                                                                const vidKey = resolveCurrentVideoId();
                                                                if (vidKey) { localStorage.setItem(`lastOneDriveLink:${vidKey}`, currentOneDriveUrl); }
                                                            } catch (_) {}
                                                            updateTempPathCopyBar();
                                                            
                                                            // Use SharePoint's embed approach instead of trying to download
                                                            // This bypasses Content-Security-Policy restrictions
                                                            fetch('import_sharepoint_video.php', {
                                                                method: 'POST',
                                                                headers: { 'Content-Type': 'application/json' },
                                                                body: JSON.stringify({
                                                                    video_id: videoId,
                                                                    sharepoint_url: directVideoUrl,
                                                                    embed_code: embedCode || ''
                                                                })
                                                            })
                                                            .then(response => response.json())
                                                            .then(data => {
                                                                if (data.success) {
                                                                    // Save link with temp path
                                                                    saveOneDriveLink(videoId, directVideoUrl, embedCode || '', videoName, data && data.temp_video_url ? data.temp_video_url : null);
                                                                    if (data.saved_path) {
                                                                        persistSavedPath(videoId, data.saved_path, data.saved_size);
                                                                    }
                                                                    // Successfully downloaded to temp folder
                                                                    switchToVideoPlayer(videoId, videoName);
                                                                    if (window.player) {
                                                                        window.player.source = {
                                                                            type: 'video',
                                                                            sources: [{ src: 'serve_video_improved.php?file=' + encodeURIComponent(data.temp_video_url), type: 'video/mp4' }],
                                                                        };
                                                                    }
                                                                    // Update the Temp Path bar for verification
                                                                    currentTempVideoPath = (data && data.temp_video_url) ? data.temp_video_url : null;
                                                                    updateTempPathCopyBar();
                                                                    alert('Video downloaded successfully! Now playing from server.');
                                                                    
                                                                // Add a debug link
                                                                const debugLink = document.createElement('a');
                                                                debugLink.href = 'video_diagnostic.php?file=' + encodeURIComponent(data.temp_video_url);
                                                                debugLink.target = '_blank';
                                                                debugLink.textContent = 'Troubleshoot Video';
                                                                debugLink.style.position = 'absolute';
                                                                debugLink.style.bottom = '10px';
                                                                debugLink.style.right = '10px';
                                                                debugLink.style.background = '#007bff';
                                                                debugLink.style.color = 'white';
                                                                debugLink.style.padding = '5px 10px';
                                                                debugLink.style.borderRadius = '4px';
                                                                debugLink.style.textDecoration = 'none';
                                                                debugLink.style.fontSize = '12px';
                                                                const wrapper = document.querySelector('.upload-interface-wrapper');
                                                                if (wrapper) {
                                                                    wrapper.appendChild(debugLink);
                                                                }
                                                                } else {
                                                                    // Download failed, fall back to direct play
                                                                    switchToVideoPlayer(videoId, videoName);
                                                                    if (window.player) {
                                                                        window.player.source = {
                                                                            type: 'video',
                                                                            sources: [{ src: directVideoUrl, type: 'video/mp4' }],
                                                                        };
                                                                    }
                                                                    console.error('Server download failed:', data.error);
                                                                    alert('Could not save to server, using direct streaming instead.');
                                                                }
                                                            })
                                                            .catch(error => {
                                                                // Error handling - fallback to direct play
                                                                switchToVideoPlayer(videoId, videoName);
                                                                if (window.player) {
                                                                    window.player.source = {
                                                                        type: 'video',
                                                                        sources: [{ src: directVideoUrl, type: 'video/mp4' }],
                                                                    };
                                                                }
                                                                console.error('Error downloading:', error);
                                                                alert('Could not save to server, using direct streaming instead.');
                                                            });
                                                            
                                                            return true;
                                                        }
                                                    }
                                                    
                                                    // Check if current page is a video file
                                                    const currentUrl = oneDriveAuthPopup.location.href;
                                                    if (currentUrl.match(/\.(mp4|webm|ogg|mov)(\?|$)/i)) {
                                                        // Direct video URL found, download it to temp folder
                                                        alert('OneDrive direct video link found! Downloading to server...');
                                                        // Track the link for copy
                                                        currentOneDriveUrl = currentUrl;
                                                        try {
                                                            const vidKey = resolveCurrentVideoId();
                                                            if (vidKey) { localStorage.setItem(`lastOneDriveLink:${vidKey}`, currentOneDriveUrl); }
                                                        } catch (_) {}
                                                        updateTempPathCopyBar();
                                                        
                                                        const formData = new FormData();
                                                        formData.append('video_id', videoId);
                                                        formData.append('direct_video_url', currentUrl);
                                                        
                                                        fetch('download_direct_video.php', {
                                                            method: 'POST',
                                                            body: formData
                                                        })
                                                        .then(response => response.json())
                                                        .then(data => {
                                                            if (data.success) {
                                                                // Save link with temp path
                                                                saveOneDriveLink(videoId, currentUrl, '', videoName, data && data.temp_video_url ? data.temp_video_url : null);
                                                                if (data.saved_path) {
                                                                    persistSavedPath(videoId, data.saved_path, data.saved_size);
                                                                }
                                                                switchToVideoPlayer(videoId, videoName);
                                                                if (window.player) {
                                                                    window.player.source = {
                                                                        type: 'video',
                                                                        sources: [{ src: 'serve_video_improved.php?file=' + encodeURIComponent(data.temp_video_url), type: 'video/mp4' }],
                                                                    };
                                                                }
                                                                // Update the Temp Path bar for verification
                                                                currentTempVideoPath = (data && data.temp_video_url) ? data.temp_video_url : null;
                                                                updateTempPathCopyBar();
                                                                alert('Video downloaded successfully! Now playing from server.');
                                                                
                                                                // Add a debug link
                                                                const debugLink = document.createElement('a');
                                                                debugLink.href = 'video_diagnostic.php?file=' + encodeURIComponent(data.temp_video_url);
                                                                debugLink.target = '_blank';
                                                                debugLink.textContent = 'Troubleshoot Video';
                                                                debugLink.style.position = 'absolute';
                                                                debugLink.style.bottom = '10px';
                                                                debugLink.style.right = '10px';
                                                                debugLink.style.background = '#007bff';
                                                                debugLink.style.color = 'white';
                                                                debugLink.style.padding = '5px 10px';
                                                                debugLink.style.borderRadius = '4px';
                                                                debugLink.style.textDecoration = 'none';
                                                                debugLink.style.fontSize = '12px';
                                                                const wrapper = document.querySelector('.upload-interface-wrapper');
                                                                if (wrapper) {
                                                                    wrapper.appendChild(debugLink);
                                                                }
                        } else {
                                                                // Fallback to direct URL
                                                                switchToVideoPlayer(videoId, videoName);
                                                                if (window.player) {
                                                                    window.player.source = {
                                                                        type: 'video',
                                                                        sources: [{ src: currentUrl, type: 'video/mp4' }],
                                                                    };
                                                                }
                                                                console.error('Server download failed:', data.error);
                                                                alert('Could not save to server, using direct streaming instead.');
                                                            }
                                                        })
                                                        .catch(error => {
                                                            // Fallback to direct URL on error
                                                            switchToVideoPlayer(videoId, videoName);
                                                            if (window.player) {
                                                                window.player.source = {
                                                                    type: 'video',
                                                                    sources: [{ src: currentUrl, type: 'video/mp4' }],
                                                                };
                                                            }
                                                            console.error('Error downloading:', error);
                                                            alert('Could not save to server, using direct streaming instead.');
                                                        });
                                                        
                                                        return true;
                                                    }
                                                    
                                                    return false;
                                                } catch (e) {
                                                    console.warn("Couldn't access popup content:", e);
                                                    return false;
                                                }
                                            };
                                            
                                                if (!tryDirectAccess()) {
                                                // Create a manual import interface
                                                const uploadInterfaceWrapper = document.querySelector('.upload-interface-wrapper');
                                                if (uploadInterfaceWrapper) {
                                                    uploadInterfaceWrapper.innerHTML = `
                                                        <div style="padding: 20px; text-align: center;">
                                                            <h3>OneDrive Video Import</h3>
                                                            <p>We couldn't automatically detect the video. Please follow these steps:</p>
                                                            <ol style="text-align: left; margin-bottom: 20px;">
                                                                <li>In the popup window, play the video</li>
                                                                <li>Right-click on the video and select "Copy video address" or similar</li>
                                                                <li>Paste the URL below</li>
                                                            </ol>
                                                            <input type="text" id="manualVideoUrl" placeholder="Paste video URL here" style="width: 100%; padding: 8px; margin-bottom: 10px;">
                                                            <button id="manualImportBtn" class="btn-primary" style="width: 100%;">Import Video</button>
                                                            <p style="margin-top: 15px;"><small>If you can't find the video URL, try opening the Network tab in browser DevTools (F12) and look for MP4 requests.</small></p>
                                                        </div>
                                                    `;
                                                    
                                                    // Add event listener to the import button
                                                    document.getElementById('manualImportBtn').addEventListener('click', function() {
                                                        const manualUrl = document.getElementById('manualVideoUrl').value.trim();
                                                        if (!manualUrl) {
                                                            alert('Please enter a video URL');
                                                            return;
                                                        }
                                                        
                                                        // Download the video using the manual URL
                                                        const formData = new FormData();
                                                        formData.append('video_id', videoId);
                                                        formData.append('direct_video_url', manualUrl);
                                                        
                                                        fetch('download_direct_video.php', {
                                                            method: 'POST',
                                                            body: formData
                                                        })
                                                        .then(response => response.json())
                                                        .then(data => {
                                                            if (data.success) {
                                                                switchToVideoPlayer(videoId, videoName);
                            if (window.player) {
                               window.player.source = {
                                    type: 'video',
                                                                        sources: [{ src: 'serve_video_improved.php?file=' + encodeURIComponent(data.temp_video_url), type: 'video/mp4' }],
                                                                    };
                                                                }
                                                                alert('Video downloaded successfully! Now playing from server.');
                                                                
                                                                // Add a debug link
                                                                const debugLink = document.createElement('a');
                                                                debugLink.href = 'video_diagnostic.php?file=' + encodeURIComponent(data.temp_video_url);
                                                                debugLink.target = '_blank';
                                                                debugLink.textContent = 'Troubleshoot Video';
                                                                debugLink.style.position = 'absolute';
                                                                debugLink.style.bottom = '10px';
                                                                debugLink.style.right = '10px';
                                                                debugLink.style.background = '#007bff';
                                                                debugLink.style.color = 'white';
                                                                debugLink.style.padding = '5px 10px';
                                                                debugLink.style.borderRadius = '4px';
                                                                debugLink.style.textDecoration = 'none';
                                                                debugLink.style.fontSize = '12px';
                                                                const wrapper = document.querySelector('.upload-interface-wrapper');
                                                                if (wrapper) {
                                                                    wrapper.appendChild(debugLink);
                                                                }
                                                                
                                                                // Close the popup if still open
                                                                if (oneDriveAuthPopup && !oneDriveAuthPopup.closed) {
                                                                    try { oneDriveAuthPopup.close(); } catch (_) {}
                                                                }
                    } else {
                                                                alert('Download failed: ' + data.error);
                                                            }
                                                        })
                                                        .catch(error => {
                                                            alert('Error: ' + error.message);
                                                        });
                                                    });
                                                }
                                                
                                                // Still try automatic detection periodically
                                                const checkInterval = setInterval(() => {
                                                    if (tryDirectAccess()) {
                                                        clearInterval(checkInterval);
                                                    } else if (oneDriveAuthPopup.closed) {
                                                        clearInterval(checkInterval);
                                                        // Don't show alert here since we have the manual UI
                                                    }
                                                }, 2000);
                                            }
                                        } catch (e) {
                                            console.error('Error in direct access fallback:', e);
                                            alert('Please navigate to the video in the popup window and watch it there, as we cannot access it directly due to security restrictions.');
                                        }
                                    } else {
                                        alert('Failed to process OneDrive video: ' + (res && res.error ? res.error : 'Unknown error'));
                                    }
                    }
                })
                .catch(err => {
                                if (retryCount < maxRetries) {
                                    setTimeout(retry, 5000);
                                } else {
                                    alert('An error occurred while processing the OneDrive link: ' + err.message);
                                }
                            });
                    };
                    setTimeout(retry, 5000);
                };

                // initial call
                callDownloadApi()
                    .then(data => {
                        if (data && data.success) {
                            handleSuccess(data);
                        } else if (data && data.auth_needed) {
                            handleAuthRequired();
                        } else {
                            // Reset UI on failure
                            hideOneDriveProgress();
                            resetOneDriveButton();
                            alert('Failed to process OneDrive video: ' + (data && data.error ? data.error : 'Unknown error'));
                        }
                    })
                    .catch(err => {
                        console.error('OneDrive processing error:', err);
                        // Reset UI on error
                        hideOneDriveProgress();
                        resetOneDriveButton();
                        alert('An error occurred while processing the OneDrive link: ' + err.message);
                });
            });
        }
    }

    // Handle Upload Form submission (for actual video file upload)
    const uploadForm = document.getElementById('uploadForm');
    const uploadModal = document.getElementById('uploadModal');
    const closeUploadModal = document.getElementById('closeUploadModal');

    const fabUpload = document.getElementById('fabUpload');
    const uploadVideoBtn = document.getElementById('uploadVideoBtn');

    if (fabUpload) {
        fabUpload.addEventListener('click', function() {
            uploadModal.style.display = 'block';
        });
    }

    if (uploadVideoBtn) {
        uploadVideoBtn.addEventListener('click', function() {
            uploadModal.style.display = 'block';
        });
    }

    if (closeUploadModal) {
        closeUploadModal.addEventListener('click', function() {
            uploadModal.style.display = 'none';
        });
    }

    // Close the modal if the user clicks outside of it
    window.addEventListener('click', function(event) {
        if (event.target == uploadModal) {
            uploadModal.style.display = 'none';
        }
    });

    // Handle actual file upload from the + icon modal
    /*
    if (uploadForm) {
        uploadForm.addEventListener('submit', function(e) {
            e.preventDefault();
            if (!currentVideoId) {
                alert('Please select a video capture first.');
                return;
            }

            const fileInput = document.getElementById('video');
            if (!fileInput || fileInput.files.length === 0) {
                alert('Please choose a video file.');
                return;
            }

            const formData = new FormData();
            formData.append('video_id', currentVideoId);
            formData.append('video', fileInput.files[0]);

            fetch('upload_existing_video.php', {
                method: 'POST',
                body: formData
            })
            .then(r => r.json())
            .then(data => {
                console.log('Upload response:', data);
                if (data && data.success) {
                    uploadModal.style.display = 'none';
                    alert('Video uploaded successfully.');
                    
                    // Use the local file name the user chose
                    const chosenFileName = (fileInput && fileInput.files && fileInput.files[0] && fileInput.files[0].name) ? fileInput.files[0].name : (document.getElementById('videoCaptureNameDisplay')?.textContent || '').trim();
                    if (currentVideoId) {
                        switchToVideoPlayer(currentVideoId, chosenFileName);
                        loadVideoAndDetails(currentVideoId, chosenFileName, false);
                    } else {
                        // Fallback to page reload if no current video
                        window.location.reload();
                    }
                } else {
                    alert('Upload failed: ' + (data.error || 'Unknown error'));
                }
            })
            .catch(err => {
                console.error('Upload error:', err);
                alert('An error occurred during upload: ' + err.message);
            });
        });
    }
    */

    // OneDrive Link Import Handler - THIS IS NOW HANDLED by attachUploadEventListeners
    /*
    const oneDriveImportBtn = document.getElementById('oneDriveImportBtn');
    if (oneDriveImportBtn) {
        oneDriveImportBtn.addEventListener('click', function() {
            const oneDriveUrl = document.getElementById('oneDriveUrl').value;
            
            // Get video ID from URL parameters or currentVideoId
            let videoId = currentVideoId || initialVideoId;
            
            if (!videoId) {
                alert('Please select a video capture first.');
                return;
            }
            if (!oneDriveUrl) {
                alert('Please enter a OneDrive share link.');
                return;
            }

            // Process the input - could be URL or embed code
            let processedData = oneDriveUrl.trim();
            let embedCode = '';
            
            // Check if it's an embed code (contains iframe)
            if (processedData.includes('<iframe') && processedData.includes('embed')) {
                embedCode = processedData;
                // Extract src URL from embed code
                const srcMatch = processedData.match(/src="([^"]+)"/);
                if (srcMatch) {
                    processedData = srcMatch[1];
                    console.log('Extracted URL from embed code:', processedData);
                }
            }
            
            // Save the processed data to database
            fetch('save_onedrive_link.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    video_id: videoId,
                    onedrive_url: processedData,
                    embed_code: embedCode
                })
            })
            .then(r => r.json())
            .then(data => {
                if (data && data.success) {
                    uploadModal.style.display = 'none';
                    
                    const videoName = document.getElementById('videoCaptureNameDisplayOneDrive').textContent;
                    
                    if (embedCode) {
                        // Use embed code - replace upload interface with iframe
                        const uploadInterfaceWrapper = document.querySelector('.upload-interface-wrapper');
                        const videoPlayerCard = document.querySelector('.video-player-card .sticky-header');
                        
                        if (uploadInterfaceWrapper && videoPlayerCard) {
                            // ONLY update the top page heading - NEVER touch Possible Improvements
                            const topHeading = document.getElementById('pageUploadHeading') || document.querySelector('.main-content-wrapper > h2');
                            if (topHeading) {
                                topHeading.textContent = processedData || (videoName || 'OneDrive Video');
                            }
                            
                            // ENSURE Possible Improvements heading is preserved
                            const improvementsHeading = document.getElementById('improvementsHeading');
                            if (improvementsHeading) {
                                improvementsHeading.textContent = 'Possible Improvements';
                            }
                            
                            // Replace upload interface with OneDrive embed
                            uploadInterfaceWrapper.innerHTML = `
                                <div class="video-player-wrapper" style="width: calc(100% + 30px); margin-left: -15px; margin-right: -15px; height: 100%; position: relative; background: #000; border-radius: 8px; overflow: hidden; box-sizing: border-box;">
                                    <div style="width: 100%; height: 250px; border-radius: 8px; overflow: hidden; display: flex; justify-content: center; align-items: center;">
                                        ${embedCode}
                                    </div>
                                    <button id="deleteVideoBtn" style="position: absolute; top: 10px; right: 10px; background: #dc3545; color: white; border: none; padding: 8px; border-radius: 50%; cursor: pointer; font-size: 0.8em; z-index: 9999; width: 32px; height: 32px; display: flex; align-items: center; justify-content: center;" title="Delete Video">
                                        <span class="material-symbols-outlined" style="font-size: 18px;">close</span>
                                    </button>
                                </div>
                            `;
                            
                            // Add event listener for the delete video button
                            const deleteVideoBtn = document.getElementById('deleteVideoBtn');
                            if (deleteVideoBtn) {
                                console.log('Adding delete button listener for OneDrive video ID:', videoId);
                                deleteVideoBtn.addEventListener('click', () => {
                                    console.log('Delete button clicked for OneDrive video ID:', videoId);
                                    // Always try to delete, even if videoId is null/undefined
                                    deleteVideo(videoId || currentVideoId || null);
                                });
                            } else {
                                console.error('OneDrive delete button not found!');
                            }
                        }
                        alert('OneDrive video embedded successfully!');
                    } else {
                        // Render external player (embed OneDrive/Stream URL) instead of Plyr
                        const fileLabel = getFileNameFromUrl(processedData);
                        const uploadInterfaceWrapper = document.querySelector('.upload-interface-wrapper');
                        const videoPlayerCard = document.querySelector('.video-player-card .sticky-header');
                        // ONLY update the top page heading - NEVER touch Possible Improvements
                        const topHeading = document.getElementById('pageUploadHeading') || document.querySelector('.main-content-wrapper > h2');
                        if (topHeading) topHeading.textContent = processedData || fileLabel || 'OneDrive Video';
                        
                        // ENSURE Possible Improvements heading is preserved
                        const improvementsHeading = document.getElementById('improvementsHeading');
                        if (improvementsHeading) {
                            improvementsHeading.textContent = 'Possible Improvements';
                        }
                        if (uploadInterfaceWrapper) {
                            uploadInterfaceWrapper.innerHTML = `
                                <div class="video-player-wrapper" style="width: 100%; height: 100%; position: relative; background: #000; border-radius: 8px; overflow: hidden; box-sizing: border-box;">
                                    <iframe src="${processedData}"
                                        style="width:100%;height:250px;border:0;"
                                        allow="autoplay; encrypted-media"
                                        allowfullscreen
                                        title="OneDrive Video"></iframe>
                                </div>`;
                        }
                        alert('OneDrive video loaded!');
                    }
                    
                    // Load video details
                    loadVideoAndDetails(currentVideoId, processedData || videoName, false);
                } else {
                    alert('Failed to save OneDrive data: ' + (data.error || 'Unknown error'));
                }
            })
            .catch(err => {
                console.error('OneDrive link save error:', err);
                alert('An error occurred while saving OneDrive link: ' + err.message);
            });
        });
    }
    */

    const videoCaptureSelection = document.getElementById('videoCaptureSelection');
    const videoCaptureNameDisplay = document.getElementById('videoCaptureNameDisplay');
    const detailsTableBody = document.getElementById('detailsTableBody');



    function adjustPlayerHeight() {
        const improvementsCard = document.querySelector('.new-table-card');
        const videoPlayerElement = document.getElementById('videoPlayer');
        const plyrContainer = document.querySelector('.plyr');

        if (improvementsCard && videoPlayerElement) {
            const setPlayerHeight = () => {
                const tableHeight = improvementsCard.offsetHeight;
                if (tableHeight > 0) {
                    videoPlayerElement.style.height = `${tableHeight}px`;
                    if (plyrContainer) {
                        plyrContainer.style.height = `${tableHeight}px`;
                    }
                } else {
                    // Try again on next tick if not laid out yet
                    setTimeout(setPlayerHeight, 100);
                }
            };
            setTimeout(setPlayerHeight, 50);
            window.addEventListener('resize', setPlayerHeight);
        }
    }

    // Observe changes in the Possible Improvements table to keep the player height in sync
    const improvementsContainerForObserver = document.querySelector('.improvements-table-container');
    if (improvementsContainerForObserver) {
        const observer = new MutationObserver(() => adjustPlayerHeight());
        observer.observe(improvementsContainerForObserver, { childList: true, subtree: true });
    }

    // This function is the single point of entry for loading video content.
    // a) `onlyLoadData = true` is for the initial page load when the server has already rendered the video.
    // b) `onlyLoadData = false` is for dynamic loads (uploads, clicking a new video) to replace the player source.
    function loadVideoAndDetails(videoId, videoName, onlyLoadData = false) {
        if (!videoId) {
            console.error("loadVideoAndDetails called with no videoId.");
            return;
        }

        currentVideoId = videoId;
        
        // Persist the current video to local storage for subsequent visits
        try {
            localStorage.setItem('lastVideoId', String(videoId));
            if (typeof videoName === 'string') {
                localStorage.setItem('lastVideoName', String(videoName));
            }
        } catch (e) { /* ignore storage errors */ }

        // Update the name display in the upload modal
        const videoCaptureNameDisplayElement = document.getElementById('videoCaptureNameDisplay');
        const videoCaptureNameDisplayOneDriveElement = document.getElementById('videoCaptureNameDisplayOneDrive');
        if (videoCaptureNameDisplayElement) {
            videoCaptureNameDisplayElement.textContent = decodeURIComponent(videoName);
        }
        if (videoCaptureNameDisplayOneDriveElement) {
            videoCaptureNameDisplayOneDriveElement.textContent = decodeURIComponent(videoName);
        }

        // Always fetch video data to check if we need to switch to video player
        fetch(`fetch_single_video.php?video_id=${videoId}`)
            .then(async response => {
                const text = await response.text();
                try {
                    return JSON.parse(text);
                } catch (e) {
                    console.error('Non-JSON response from fetch_single_video.php:', text);
                    throw new Error('Invalid JSON from fetch_single_video.php');
                }
            })
            .then(videoData => {
                console.log('loadVideoAndDetails - fetch response:', videoData);
                
                if (videoData.success && videoData.video) {
                    const hasVideoFile = videoData.video.video_path || videoData.video.file_size;
                    console.log('Video data loaded:', {
                        videoId: videoId,
                        videoName: videoName,
                        hasFile: hasVideoFile,
                        videoPath: videoData.video.video_path,
                        fileSize: videoData.video.file_size
                    });
                    
                    // Check if we need to switch to video player interface
                    const uploadInterfaceWrapper = document.querySelector('.upload-interface-wrapper');
                    const isUploadInterface = uploadInterfaceWrapper && uploadInterfaceWrapper.querySelector('.upload-tabs');
                    
                    if (isUploadInterface && hasVideoFile) {
                        // Switch to video player interface
                        console.log('Switching to video player - video has file');
                        switchToVideoPlayer(videoId, videoName);
                        
                        // Update URL to include video parameters for persistence
                        const newUrl = new URL(window.location);
                        newUrl.searchParams.set('video_id', videoId);
                        if (videoName) {
                            newUrl.searchParams.set('video_name', encodeURIComponent(videoName));
                        }
                        window.history.replaceState({}, '', newUrl);
                    } else if (!hasVideoFile) {
                        console.log('Video exists but has no DB file - checking OneDrive link');
                        // Update headings regardless
                        const videoCaptureNameDisplayElement = document.getElementById('videoCaptureNameDisplay');
                        const videoCaptureNameDisplayOneDriveElement = document.getElementById('videoCaptureNameDisplayOneDrive');
                        if (videoCaptureNameDisplayElement) {
                            videoCaptureNameDisplayElement.textContent = videoName || 'Video capture selected';
                        }
                        if (videoCaptureNameDisplayOneDriveElement) {
                            videoCaptureNameDisplayOneDriveElement.textContent = videoName || 'Video capture selected';
                        }

                        // Check for OneDrive link data for this video
                        fetch('manage_onedrive_links.php', {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json' },
                            body: JSON.stringify({ action: 'get_by_video_id', video_id: videoId })
                        })
                        .then(response => response.json())
                        .then(data => {
                            if (data.success && data.link) {
                                console.log('Found OneDrive link data:', data.link);
                                // Restore OneDrive URL and temp path for the copy buttons
                                currentOneDriveUrl = data.link.onedrive_url;
                                try {
                                    const vidKey = resolveCurrentVideoId();
                                    if (vidKey) { localStorage.setItem(`lastOneDriveLink:${vidKey}`, currentOneDriveUrl); }
                                } catch (_) {}
                                if (data.link.temp_path) {
                                    currentTempVideoPath = data.link.temp_path;
                                }
                                updateTempPathCopyBar();

                                // Stream immediately via server endpoint which searches uploads and temp folders
                                const playUrl = `get_video_file.php?video_id=${videoId}&t=${Date.now()}`;
                                console.log('Setting player to stream via get_video_file.php:', playUrl);
                                switchToVideoPlayer(videoId, videoName);
                                const videoPlayer = document.getElementById('videoPlayer');
                                if (videoPlayer && window.player) {
                                    window.player.source = {
                                        type: 'video',
                                        sources: [{ src: playUrl, type: 'video/mp4' }]
                                    };
                                    videoPlayer.style.display = 'block';
                                }
                            } else {
                                console.log('No OneDrive link found for this video');
                                // Still try temp probe in case file exists
                                const probeUrl = `get_video_file.php?video_id=${videoId}&t=${Date.now()}`;
                                fetch(probeUrl, { method: 'HEAD', cache: 'no-store' })
                                    .then(resp => {
                                        if (resp.ok) {
                                            console.log('Temp stream available without OneDrive link');
                                            switchToVideoPlayer(videoId, videoName);
                                            const videoPlayer = document.getElementById('videoPlayer');
                                            if (videoPlayer && window.player) {
                                                window.player.source = {
                                                    type: 'video',
                                                    sources: [{ src: probeUrl, type: 'video/mp4' }]
                                                };
                                                videoPlayer.style.display = 'block';
                                            }
                                        }
                                    })
                                    .catch(err => {
                                        console.log('Temp stream probe failed:', err);
                                    });
                            }
                        })
                        .catch(error => {
                            console.error('Error fetching OneDrive link:', error);
                        });
                    }
                    
                    if (!onlyLoadData) {
                        // This block handles replacing the video in the player (for dynamic loads)
                        const videoPlayer = document.getElementById('videoPlayer');
                        if (videoPlayer && (videoData.video.video_path || videoData.video.file_size)) {
                            let videoUrl = '';
                            
                            // Check if video_path is a OneDrive URL
                            if (videoData.video.video_path && videoData.video.video_path.startsWith('http')) {
                                // Use OneDrive URL directly
                                videoUrl = videoData.video.video_path;
                                console.log('Using OneDrive URL directly:', videoUrl);
                            } else {
                                // Use local file via get_video_file.php
                                videoUrl = `get_video_file.php?video_id=${videoId}&t=${Date.now()}`;
                                console.log('Using local file via get_video_file.php:', videoUrl);
                            }
                            
                            // Use Plyr's API to change source
                            if(window.player) {
                                window.player.source = {
                                    type: 'video',
                                    sources: [{
                                        src: videoUrl,
                                        type: guessMimeFromFilename(videoData.video.video_path || videoName || 'video.mp4'),
                                    }],
                                };
                            }
                            videoPlayer.style.display = 'block';
                        } else if (videoPlayer) {
                            videoPlayer.style.display = 'none';
                        }
                    }
                } else {
                    console.error('Failed to load video data:', videoData.error);
                    // Video not found, clear localStorage and stay on upload interface
                    localStorage.removeItem('lastVideoId');
                    localStorage.removeItem('lastVideoName');
                    currentVideoId = null;
                    
                    // Clear URL parameters
                    const newUrl = new URL(window.location);
                    newUrl.searchParams.delete('video_id');
                    newUrl.searchParams.delete('video_name');
                    window.history.replaceState({}, '', newUrl);
                }
            })
            .catch(error => {
                console.error('Error fetching video data:', error);
                // On error, clear localStorage and stay on upload interface
                localStorage.removeItem('lastVideoId');
                localStorage.removeItem('lastVideoName');
                currentVideoId = null;
            });

        // This block always runs to load the associated table data
        const detailsTableBody = document.getElementById('detailsTableBody');
        console.log(`Fetching video details for videoId: ${videoId}`);
        fetch(`fetch_video_details.php?video_id=${videoId}`)
            .then(async response => {
                console.log('Video details response received:', response.status);
                const text = await response.text();
                try {
                    return JSON.parse(text);
                } catch (e) {
                    console.error('Non-JSON response from fetch_video_details.php:', text);
                    throw new Error('Invalid JSON from fetch_video_details.php');
                }
            })
                        .then(detailsData => {
                console.log('Video details data:', detailsData);
                lastDetailsData = detailsData; // Cache for later use
                detailsTableBody.innerHTML = ''; // Clear existing details
                if (detailsData.success && detailsData.details) {
                                detailsData.details.forEach((detail, index) => {
                                    const newRow = detailsTableBody.insertRow();
                                    newRow.dataset.id = detail.id;
                                    // Always use sequential number for display (1, 2, 3...)
                                    const displayId = index + 1;
                                    newRow.innerHTML = `
                                        <td>${displayId}</td>
                            <td><textarea class="form-control auto-expand" name="operator" rows="1">${detail.operator || ''}</textarea></td>
                            <td><textarea class="form-control auto-expand" name="description" rows="1">${detail.description || ''}</textarea></td>
                                        <td>
                                            <select class="form-control" name="va_nva_enva">
                                                <option value="VA" ${detail.va_nva_enva === 'VA' ? 'selected' : ''}>VA</option>
                                                <option value="NVA" ${detail.va_nva_enva === 'NVA' ? 'selected' : ''}>NVA</option>
                                                <option value="ENVA" ${detail.va_nva_enva === 'ENVA' ? 'selected' : ''}>ENVA</option>
                                            </select>
                                        </td>
                            <td>
                                <select class="form-control" name="activity_type">
                                    <option value="manual" ${(detail.activity_type || 'manual') === 'manual' ? 'selected' : ''}>manual</option>
                                    <option value="walk" ${(detail.activity_type || 'manual') === 'walk' ? 'selected' : ''}>walk</option>
                                    <option value="auto" ${(detail.activity_type || 'manual') === 'auto' ? 'selected' : ''}>auto</option>
                                            </select>
                                        </td>
                                        <td><button class="btn-danger delete-row-btn" data-id="${detail.id}">Delete</button></td>
                                        <td>
                                            <div class="time-input-container">
                                    <input type="text" class="form-control" name="start_time" value="${detail.start_time || ''}">
                                                <button class="btn-get-time" title="Get Current Time"><span class="material-symbols-outlined">schedule</span></button>
                                                <button class="btn-play-time" title="Play from this time"><span class="material-symbols-outlined">play_arrow</span></button>
                                            </div>
                                        </td>
                                        <td>
                                            <div class="time-input-container">
                                    <input type="text" class="form-control" name="end_time" value="${detail.end_time || ''}">
                                                <button class="btn-get-time" title="Get Current Time"><span class="material-symbols-outlined">schedule</span></button>
                                                <button class="btn-play-time" title="Play from this time"><span class="material-symbols-outlined">play_arrow</span></button>
                                            </div>
                                        </td>
                                    `;
                                });
                                // Re-attach auto-expand after rendering details rows
                                if (typeof attachAutoExpandListeners === 'function') {
                                    attachAutoExpandListeners();
                                }
                            } else {
                    detailsTableBody.innerHTML = `<tr><td colspan="8">${detailsData.error || 'No details found.'}</td></tr>`;
                            }

                // Now fetch possible improvements, as it depends on video details for dropdowns
                console.log(`Fetching possible improvements for videoId: ${videoId}`);
                return fetch(`fetch_possible_improvements.php?video_id=${videoId}`);
            })
            .then(async response => {
                console.log('Possible improvements response received:', response.status);
                const text = await response.text();
                try {
                    return JSON.parse(text);
                } catch (e) {
                    console.error('Non-JSON response from fetch_possible_improvements.php:', text);
                    throw new Error('Invalid JSON from fetch_possible_improvements.php');
                }
            })
                                .then(improvementsData => {
                console.log('Possible improvements data:', improvementsData);
                                    const improvementsTableBody = document.getElementById('improvementsTableBody');
                                    improvementsTableBody.innerHTML = '';
                if (improvementsData.success && improvementsData.improvements) {
                                        improvementsData.improvements.forEach((imp, index) => {
                        const newRow = improvementsTableBody.insertRow();
                                            newRow.dataset.id = imp.id || null; // Keep database ID for operations
                                            
                                            // Create dropdown for ID selection using id_fe values from video details
                                            // Use the actual video_detail_id for selection
                                            const idDropdown = createIdDropdown(lastDetailsData?.details || [], imp.video_detail_id || '');
                                            newRow.innerHTML = `
                            <td>${idDropdown}</td>
                            <td><input type="text" class="form-control" name="cycle_number" placeholder="Cycle#" value="${imp.cycle_number || ''}"></td>
                            <td><textarea class="form-control auto-expand" name="improvement" placeholder="Improvement" rows="1">${imp.improvement || ''}</textarea></td>
                            <td><textarea class="form-control auto-expand" name="type_of_benefits" placeholder="Benefits" rows="1">${imp.type_of_benefits || ''}</textarea></td>
                                                <td><button class="btn-danger delete-row-btn" data-id="${imp.id || 'null'}">Delete</button></td>
                                            `;
                        });
                        // Re-attach auto-expand after rendering improvements rows
                        if (typeof attachAutoExpandListeners === 'function') {
                            attachAutoExpandListeners();
                        }
                } else {
                    improvementsTableBody.innerHTML = `<tr><td colspan="5">${improvementsData.error || 'No improvements found.'}</td></tr>`;
                }
            })
            .catch(error => {
                console.error("Error fetching video data tables:", error);
                detailsTableBody.innerHTML = `<tr><td colspan="8">A network error occurred while loading details.</td></tr>`;
                document.getElementById('improvementsTableBody').innerHTML = `<tr><td colspan="5">A network error occurred while loading improvements.</td></tr>`;
            });
    }

    // Auto-expand logic for all textareas with class 'auto-expand'
    function autoExpandTextarea(el) {
        el.style.height = 'auto';
        el.style.height = (el.scrollHeight) + 'px';
    }
    function attachAutoExpandListeners() {
        document.querySelectorAll('textarea.auto-expand').forEach(function(textarea) {
            textarea.addEventListener('input', function() {
                autoExpandTextarea(this);
            });
            // Initial resize
            autoExpandTextarea(textarea);
        });
    }
    // Attach after every table render
    setTimeout(attachAutoExpandListeners, 0);

    // --- INITIAL PAGE LOAD ---
    const bodyEl = document.querySelector('body');
    const initialVideoIdFromServer = bodyEl.dataset.videoId;
    const initialVideoNameFromServer = bodyEl.dataset.videoName;

    console.log('Initial page load - videoId from server:', initialVideoIdFromServer, 'videoName:', initialVideoNameFromServer);
    console.log('URL parameters - videoId:', initialVideoId, 'videoName:', initialVideoName);

    // Make sure event listeners are attached on initial load
    attachUploadEventListeners();

    // Priority order for video loading:
    // 1. URL parameters (highest priority - for direct links)
    // 2. Server-provided data attributes
    // 3. localStorage (lowest priority - for persistence)
    
    let videoIdToLoad = null;
    let videoNameToLoad = null;
    let loadSource = '';

    if (initialVideoId && initialVideoId.trim() !== '') {
        // URL parameters have highest priority
        videoIdToLoad = initialVideoId;
        videoNameToLoad = initialVideoName || '';
        loadSource = 'URL parameters';
    } else if (initialVideoIdFromServer && initialVideoIdFromServer.trim() !== '') {
        // Server provided data has second priority
        videoIdToLoad = initialVideoIdFromServer;
        videoNameToLoad = initialVideoNameFromServer || '';
        loadSource = 'server data attributes';
    } else {
        // Try localStorage as fallback
        try {
            const storedId = localStorage.getItem('lastVideoId');
            const storedName = localStorage.getItem('lastVideoName') || '';
            if (storedId) {
                videoIdToLoad = storedId;
                videoNameToLoad = storedName;
                loadSource = 'localStorage';
            }
        } catch (e) {
            console.error("Could not access local storage.", e);
        }
    }

    if (videoIdToLoad) {
        console.log(`Initial load: Loading video from ${loadSource} - videoId: ${videoIdToLoad}, videoName: ${videoNameToLoad}`);
        currentVideoId = videoIdToLoad;
        
        // Load video data and check if it has a file
        loadVideoAndDetails(videoIdToLoad, videoNameToLoad, false);
        
        // Update URL to reflect current video (for bookmarking/sharing)
        if (loadSource !== 'URL parameters') {
            const newUrl = new URL(window.location);
            newUrl.searchParams.set('video_id', videoIdToLoad);
            if (videoNameToLoad) {
                newUrl.searchParams.set('video_name', encodeURIComponent(videoNameToLoad));
            }
            window.history.replaceState({}, '', newUrl);
        }
    } else {
        console.log('No video found from any source. Staying on upload interface.');
        // Load saved OneDrive links even when no video is loaded
        loadSavedOneDriveLinks();
    }

    // --- EVENT HANDLERS ---
    
    // Upload Form Submission (handled earlier in the script)

    const addRowBtn = document.getElementById('addRowBtn');
    if (addRowBtn) {
        addRowBtn.addEventListener('click', function() {
            const currentRows = detailsTableBody.querySelectorAll('tr');
            const newId = currentRows.length + 1;
            const newRow = detailsTableBody.insertRow();
            newRow.dataset.id = null;

            let previousEndTime = '';
            if (currentRows.length > 0) {
                const lastRow = currentRows[currentRows.length - 1];
                const lastRowEndTimeInput = lastRow.querySelector('input[name="end_time"]');
                if (lastRowEndTimeInput) {
                    previousEndTime = lastRowEndTimeInput.value;
                }
            }

            newRow.innerHTML = `
                <td>${newId}</td>
                <td><textarea class="form-control auto-expand" name="operator" placeholder="Operator" rows="1"></textarea></td>
                <td><textarea class="form-control auto-expand" name="description" placeholder="Description" rows="1"></textarea></td>
                <td>
                    <select class="form-control" name="va_nva_enva">
                        <option value="VA">VA</option>
                        <option value="NVA">NVA</option>
                        <option value="ENVA">ENVA</option>
                    </select>
                </td>
                <td>
                    <select class="form-control" name="activity_type">
                        <option value="manual">manual</option>
                        <option value="walk">walk</option>
                        <option value="auto">auto</option>
                    </select>
                </td>
                <td><button class="btn-danger delete-row-btn">Delete</button></td>
                <td>
                    <div class="time-input-container">
                        <input type="text" class="form-control" name="start_time" placeholder="Start Time" value="${previousEndTime}">
                        <button class="btn-get-time" title="Get Current Time"><span class="material-symbols-outlined">schedule</span></button>
                        <button class="btn-play-time" title="Play from this time"><span class="material-symbols-outlined">play_arrow</span></button>
                    </div>
                </td>
                <td>
                    <div class="time-input-container">
                        <input type="text" class="form-control" name="end_time" placeholder="End Time">
                        <button class="btn-get-time" title="Get Current Time"><span class="material-symbols-outlined">schedule</span></button>
                        <button class="btn-play-time" title="Play from this time"><span class="material-symbols-outlined">play_arrow</span></button>
                    </div>
                </td>
            `;
            
            // The sticky header is now handled by the sticky-header class
            // Attach auto-expand listeners for newly added textareas
            if (typeof attachAutoExpandListeners === 'function') {
                attachAutoExpandListeners();
            }
        });
    }

    detailsTableBody.addEventListener('click', function(event) {
        const target = event.target;
        const deleteButton = target.closest('.delete-row-btn');
        const getTimeButton = target.closest('.btn-get-time');
        const playButton = target.closest('.btn-play-time');

        if (getTimeButton) {
            if (window.player.paused) {
                const container = getTimeButton.closest('.time-input-container');
                const input = container.querySelector('input');
                const currentTime = window.player.currentTime;
                const hours = Math.floor(currentTime / 3600).toString().padStart(2, '0');
                const minutes = Math.floor((currentTime % 3600) / 60).toString().padStart(2, '0');
                const seconds = Math.floor(currentTime % 60).toString().padStart(2, '0');
                input.value = `${hours}:${minutes}:${seconds}`;
            } else {
                alert('Please pause the video to get the current time.');
            }
        } else if (deleteButton) {
            const row = deleteButton.closest('tr');
            const detailId = row.dataset.id;

            if (detailId && detailId !== 'null') {
                if (confirm('Are you sure you want to delete this video detail?')) {
                    fetch('delete_item.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                        body: `id=${detailId}&type=video_detail`,
                    })
                    .then(response => response.json())
                    .then(data => {
                        if (data.success) {
                            alert('Video detail deleted successfully!');
                            const deletedId = detailId;
                            row.remove();
                            updateDetailsRowNumbers();
                            // Reset any improvements referencing this ID back to "Select ID"
                            rebuildImprovementsIdSelects(deletedId);
                        } else {
                            alert('Error deleting video detail: ' + data.error);
                        }
                    })
                    .catch(error => console.error('Error:', error));
                }
            } else {
                if (confirm('Are you sure you want to delete this new row?')) {
                    row.remove();
                    updateDetailsRowNumbers();
                }
            }
        } else if (playButton) {
            const timeInput = playButton.closest('.time-input-container').querySelector('input');
            const time = timeInput.value;
            const timeParts = time.split(':');
            if (timeParts.length === 3) {
                const totalSeconds = parseInt(timeParts[0], 10) * 3600 + parseInt(timeParts[1], 10) * 60 + parseInt(timeParts[2], 10);
                if (!isNaN(totalSeconds)) {
                    window.player.currentTime = totalSeconds;
                    window.player.play();
                }
            }
        }
    });

    const saveAllDetailsBtn = document.getElementById('saveAllDetailsBtn');
    console.log('Save all details button found:', !!saveAllDetailsBtn);
    
    if (saveAllDetailsBtn) {
        saveAllDetailsBtn.addEventListener('click', async function() {
            console.log('Save all details button clicked');
            console.log('Current video ID:', currentVideoId);
            // Fallback: derive video ID from DOM or localStorage if not set yet
            if (!currentVideoId) {
                const bodyVid = (document.body && document.body.dataset) ? (document.body.dataset.videoId || '') : '';
                const storedId = (function(){ try { return localStorage.getItem('lastVideoId'); } catch(e){ return null; } })();
                if (bodyVid && bodyVid.trim() !== '') {
                    currentVideoId = bodyVid.trim();
                } else if (storedId) {
                    currentVideoId = storedId;
                }
                console.log('Derived currentVideoId fallback:', currentVideoId);
            }

            if (!currentVideoId) {
                alert('Please select a video first.');
                return;
            }

            const allDetails = [];
            const rows = detailsTableBody ? detailsTableBody.querySelectorAll('tr') : [];
            console.log('Number of rows found:', rows.length);
            let allFilled = true;

            rows.forEach(row => {
                // Only require core fields; time fields are optional
                const required = [
                    row.querySelector('textarea[name="operator"], input[name="operator"]'),
                    row.querySelector('textarea[name="description"], input[name="description"]'),
                    row.querySelector('select[name="va_nva_enva"]'),
                    row.querySelector('select[name="activity_type"]'),
                ];
                required.forEach(el => {
                    if (!el || !el.value || !el.value.trim()) {
                        allFilled = false;
                        if (el) el.style.border = '1px solid red';
                    } else {
                        el.style.border = '';
                    }
                });
            });

            if (!allFilled) {
                alert('Please fill all details');
                return;
            }

            rows.forEach((row, index) => {
                const operatorEl = row.querySelector('textarea[name="operator"], input[name="operator"]');
                const descriptionEl = row.querySelector('textarea[name="description"], input[name="description"]');
                const vaEl = row.querySelector('select[name="va_nva_enva"]');
                const activityTypeEl = row.querySelector('select[name="activity_type"]');
                const startTimeEl = row.querySelector('input[name="start_time"]');
                const endTimeEl = row.querySelector('input[name="end_time"]');
                // Earlier validation ensures required fields are present. Proceed safely and default times if missing.
                const id_fe = index + 1;
                allDetails.push({
                    id: row.dataset.id,
                    id_fe: id_fe,
                    operator: operatorEl ? operatorEl.value : '',
                    description: descriptionEl ? descriptionEl.value : '',
                    va_nva_enva: vaEl ? vaEl.value : '',
                    activity_type: activityTypeEl ? activityTypeEl.value : 'manual',
                    start_time: startTimeEl ? startTimeEl.value : '',
                    end_time: endTimeEl ? endTimeEl.value : '',
                    video_id: currentVideoId
                });
            });
            
            console.log('All details being saved:', allDetails);
            console.log('Current video ID:', currentVideoId);
            console.log('Number of details to save:', allDetails.length);

            try {
                const response = await fetch('save_video_detail.php', {
                    method: 'POST',
                    headers: { 
                        'Content-Type': 'application/json',
                        'Accept': 'application/json'
                    },
                    body: JSON.stringify({ details: allDetails })
                });
                
                console.log('Response status:', response.status);
                console.log('Response ok:', response.ok);
                
                // Get the raw response text first
                const responseText = await response.text();
                console.log('Raw response:', responseText);
                
                // Try to parse as JSON
                let data;
                try {
                    data = JSON.parse(responseText);
                    console.log('Response data:', data);
                } catch (parseError) {
                    console.error('JSON Parse Error:', parseError);
                    console.error('Response text:', responseText);
                    alert('Invalid JSON response from server: ' + parseError.message + '\nRaw: ' + responseText);
                    return;
                }
                
                if (data.success) {
                    if (data.warning) {
                        alert('Video details saved successfully!\n\nWarning: ' + data.warning);
                    } else {
                        alert('All video details saved successfully!');
                    }
                    const safeVideoName = (document.getElementById('videoCaptureNameDisplay')?.textContent || localStorage.getItem('lastVideoName') || '').trim();
                    loadVideoAndDetails(currentVideoId, safeVideoName);
                } else {
                    console.error('Save error:', data);
                    alert('Error saving details: ' + (data.error || 'Unknown error'));
                }
            } catch (error) {
                console.error('Error saving details:', error);
                console.error('Error details:', error.message, error.stack);
                alert('An error occurred while saving details: ' + error.message);
            }
        });
    }

    const addRowBenefitsBtn = document.getElementById('addRowBenefitsBtn');
    const improvementsTableBody = document.getElementById('improvementsTableBody');
    if (addRowBenefitsBtn) {
        addRowBenefitsBtn.addEventListener('click', function() {
            // Check if video details exist
            if (!lastDetailsData || !lastDetailsData.success || !lastDetailsData.details || lastDetailsData.details.length === 0) {
                alert('Please add video details first before adding improvements.');
                return;
            }
            
            // Get the first video detail ID as default
            const firstDetailId = lastDetailsData.details[0].id;
            
            const newRow = improvementsTableBody.insertRow(); // adds at the bottom
            newRow.dataset.id = null; // Will be set after saving to database
            
            // Get the next sequential number for display
            const currentRows = improvementsTableBody.querySelectorAll('tr');
            const displayId = currentRows.length; // This will be the next number

            // Create dropdown for ID selection using id_fe values from video details
            const idDropdown = createIdDropdown(lastDetailsData?.details || [], '');
            
            newRow.innerHTML = `
                <td>${idDropdown}</td>
                <td><input type="text" class="form-control" name="cycle_number" placeholder="Cycle#"></td>
                <td><textarea class="form-control auto-expand" name="improvement" placeholder="Improvement" rows="1"></textarea></td>
                <td><textarea class="form-control auto-expand" name="type_of_benefits" placeholder="Benefits" rows="1"></textarea></td>
                <td><button class="btn-danger delete-row-btn" data-id="${newRow.dataset.id}">Delete</button></td>
            `;
            // Re-attach auto-expand listeners to the new textareas
            if (typeof attachAutoExpandListeners === 'function') {
                attachAutoExpandListeners();
            }
            adjustPlayerHeight();
        });
    }

    if (improvementsTableBody) {
        improvementsTableBody.addEventListener('click', function(event) {
            const target = event.target;
            if (target.classList.contains('delete-row-btn')) {
                const row = target.closest('tr');
                const improvementId = row.dataset.id;

                if (improvementId && improvementId !== 'null') {
                    if (confirm('Are you sure you want to delete this improvement?')) {
                        fetch('delete_item.php', {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                            body: `id=${improvementId}&type=possible_improvement`,
                        })
                        .then(response => response.json())
                        .then(data => {
                            if (data.success) {
                                alert('Improvement deleted successfully!');
                                row.remove();
                                adjustPlayerHeight();
                            } else {
                                alert('Error deleting improvement: ' + data.error);
                            }
                        })
                        .catch(error => console.error('Error:', error));
                    }
                } else {
                    if (confirm('Are you sure you want to delete this new row?')) {
                        row.remove();
                        adjustPlayerHeight();
                    }
                }
            }
        });
    }

    const saveAllBenefitsBtn = document.getElementById('saveAllBenefitsBtn');
    if (saveAllBenefitsBtn) {
        saveAllBenefitsBtn.addEventListener('click', async function() {
            // Ensure we have a video ID
            if (!currentVideoId) {
                const derived = resolveCurrentVideoId();
                if (derived) currentVideoId = derived;
            }
            if (!currentVideoId) {
                alert('Please select a video first.');
                return;
            }

            const allImprovements = [];
            const rows = improvementsTableBody.querySelectorAll('tr');
            let allFilled = true;

            rows.forEach(row => {
                const inputs = row.querySelectorAll('input, select, textarea');
                inputs.forEach(input => {
                    if (!input.value.trim()) {
                        allFilled = false;
                        input.style.border = '1px solid red';
                    } else {
                        input.style.border = '';
                    }
                });
            });

            if (!allFilled) {
                alert('Please fill all improvement details');
                return;
            }

            rows.forEach(row => {
                allImprovements.push({
                    id: row.dataset.id,
                    // Read from the dropdown select, not the cell text
                    video_detail_id: (row.querySelector('select[name="video_detail_id"]')?.value || '').trim(),
                    cycle_number: row.querySelector('input[name="cycle_number"]').value,
                    improvement: row.querySelector('textarea[name="improvement"], input[name="improvement"]').value,
                    type_of_benefits: row.querySelector('textarea[name="type_of_benefits"], input[name="type_of_benefits"]').value,
                    video_id: currentVideoId || null
                });
            });

            try {
                const response = await fetch('save_possible_improvement.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ improvements: allImprovements })
                });
                const raw = await response.text();
                let data;
                try {
                    data = JSON.parse(raw);
                } catch (e) {
                    console.error('Non-JSON response from save_possible_improvement.php:', raw);
                    throw new Error('Invalid JSON from server');
                }
                if (data.success) {
                    alert('All improvements saved successfully!');
                } else {
                    alert('Error saving improvements: ' + (data.error || 'Unknown error'));
                }
            } catch (error) {
                console.error('Error saving improvements:', error);
                alert('An error occurred while saving improvements.');
            }
        });
    }




    // Possible Improvements Section Functionality
    const improvementsAddRow = document.getElementById('improvementsAddRow');
    const improvementsSaveAll = document.getElementById('improvementsSaveAll');



    if (improvementsAddRow && improvementsTableBody) {
        // Add row functionality
        improvementsAddRow.addEventListener('click', function () {
            // Get the current video details to assign an ID
            const currentVideoDetails = lastDetailsData?.details || [];
            if (currentVideoDetails.length === 0) {
                alert('Please add video details first before adding improvements.');
                return;
            }
            
            // Get the first video detail ID as default
            const firstDetailId = currentVideoDetails[0].id;
            
            const newRow = improvementsTableBody.insertRow(); // adds at the bottom
            newRow.dataset.id = null; // Will be set after saving to database
            
            // Get the next sequential number for display
            const currentRows = improvementsTableBody.querySelectorAll('tr');
            const displayId = currentRows.length; // This will be the next number
            
            // Create dropdown for ID selection using id_fe values from video details
            const idDropdown = createIdDropdown(lastDetailsData?.details || [], '');
            
            newRow.innerHTML = `
                <td>${idDropdown}</td>
                <td><input type="text" class="form-control" name="cycle_number" placeholder="Cycle"></td>
                <td><input type="text" class="form-control" name="improvement" placeholder="Describe improvement"></td>
                <td><input type="text" class="form-control" name="type_of_benefits" placeholder="Benefit"></td>
                <td>
                    <button class="delete-row-btn" title="Delete Row" style="background: #dc3545; color: white; border: none; padding: 4px 8px; border-radius: 4px; cursor: pointer; font-size: 0.8em;">
                        Delete
                    </button>
                </td>
            `;
        });
    }

    if (improvementsTableBody) {
        // Delete row functionality
        improvementsTableBody.addEventListener('click', function (e) {
            if (e.target.closest('.delete-row-btn')) {
                e.target.closest('tr').remove();
            }
        });
    }

    if (improvementsSaveAll && improvementsTableBody) {
        // Save all functionality
        improvementsSaveAll.addEventListener('click', function () {
            const rows = improvementsTableBody.querySelectorAll('tr');
            const data = [];
            let valid = true;
            
            rows.forEach((row, idx) => {
                // Get video_detail_id from the dropdown select element
                const videoDetailIdSelect = row.querySelector('select[name="video_detail_id"]');
                const videoDetailId = videoDetailIdSelect ? videoDetailIdSelect.value.trim() : '';
                const cycleNumber = row.querySelector('input[name="cycle_number"]')?.value.trim() || '';
                const improvement = row.querySelector('input[name="improvement"]')?.value.trim() || '';
                const typeOfBenefits = row.querySelector('input[name="type_of_benefits"]')?.value.trim() || '';
                
                console.log(`Row ${idx}: videoDetailId=${videoDetailId}, cycleNumber=${cycleNumber}, improvement=${improvement}, typeOfBenefits=${typeOfBenefits}`);
                
                if (!videoDetailId || !cycleNumber || !improvement || !typeOfBenefits) {
                    valid = false;
                    row.style.background = '#fff3cd';
                    console.log(`Row ${idx} validation failed`);
                } else {
                    row.style.background = '';
                    data.push({ 
                        id: row.dataset.id,
                        video_detail_id: videoDetailId,
                        cycle_number: cycleNumber, 
                        improvement, 
                        type_of_benefits: typeOfBenefits,
                        video_id: currentVideoId || null
                    });
                }
            });
            
            if (!valid) {
                alert('Please fill all fields in every row including selecting an ID.');
                return;
            }
            
            if (data.length === 0) {
                alert('No data to save.');
                return;
            }
            
            // Save to backend
            fetch('save_possible_improvement.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ improvements: data })
            })
            .then(async r => {
                const text = await r.text();
                try {
                    return JSON.parse(text);
                } catch (e) {
                    console.error('Non-JSON response from save_possible_improvement.php:', text);
                    throw new Error('Invalid JSON from server');
                }
            })
            .then(resp => {
                if (resp.success) {
                    alert('Improvements saved successfully!');
                } else {
                    alert('Error saving: ' + (resp.error || 'Unknown error'));
                }
            })
            .catch(err => {
                console.error('Save error:', err);
                alert('Network error while saving.');
            });
        });
    }

    function updateDetailsRowNumbers() {
        if (detailsTableBody) {
            detailsTableBody.querySelectorAll('tr').forEach((row, idx) => {
                // Update the first cell to show sequential number (1, 2, 3...)
                const firstCell = row.cells[0];
                if (firstCell) {
                    firstCell.textContent = idx + 1;
                }
            });
        }
    }

    function updateImprovementsRowNumbers() {
        if (improvementsTableBody) {
            improvementsTableBody.querySelectorAll('tr').forEach((row, idx) => {
                // Update the first cell to show sequential number (1, 2, 3...)
                const firstCell = row.cells[0];
                if (firstCell) {
                    firstCell.textContent = idx + 1;
                }
            });
        }
    }

    // Function to create ID dropdown for improvements table
    function createIdDropdown(videoDetails, selectedValue = '') {
        if (!videoDetails || videoDetails.length === 0) {
            return '<select class="form-control" name="video_detail_id"><option value="">No details available</option></select>';
        }
        
        let dropdown = '<select class="form-control" name="video_detail_id">';
        dropdown += '<option value="">Select ID</option>';
        
        videoDetails.forEach(detail => {
            const id_fe = detail.id_fe || detail.id; // Use id_fe if available, fallback to id
            const actualId = detail.id; // Use actual database ID for the value
            const isSelected = selectedValue == actualId ? 'selected' : '';
            dropdown += `<option value="${actualId}" ${isSelected}>${id_fe}</option>`;
        });
        
        dropdown += '</select>';
        return dropdown;
    }

    // Helper: when a video detail is deleted, clear selections in improvements that pointed to it
    function rebuildImprovementsIdSelects(deletedDetailId) {
        try {
            // Keep lastDetailsData in sync (remove deleted detail)
            if (lastDetailsData && Array.isArray(lastDetailsData.details)) {
                lastDetailsData.details = lastDetailsData.details.filter(d => String(d.id) !== String(deletedDetailId));
            }
            const selects = document.querySelectorAll('#improvementsTableBody select[name="video_detail_id"]');
            selects.forEach(sel => {
                const currentVal = sel.value;
                const newSelected = (String(currentVal) === String(deletedDetailId)) ? '' : currentVal;
                // Rebuild options
                sel.innerHTML = '';
                const emptyOpt = document.createElement('option');
                emptyOpt.value = '';
                emptyOpt.textContent = 'Select ID';
                sel.appendChild(emptyOpt);
                const details = lastDetailsData && Array.isArray(lastDetailsData.details) ? lastDetailsData.details : [];
                details.forEach(detail => {
                    const id_fe = detail.id_fe || detail.id;
                    const opt = document.createElement('option');
                    opt.value = String(detail.id);
                    opt.textContent = id_fe;
                    if (newSelected && String(newSelected) === String(detail.id)) opt.selected = true;
                    sel.appendChild(opt);
                });
            });
        } catch (e) {
            console.warn('rebuildImprovementsIdSelects error:', e);
        }
    }

    // Minimal robust handler for any form with id="uploadForm" (inline or modal)
    /*
    document.addEventListener('submit', function(e) {
        const form = e.target && e.target.matches && e.target.matches('#uploadForm') ? e.target : null;
        if (!form) return;
        e.preventDefault();
        if (!currentVideoId) {
            alert('Please select a video capture first.');
            return;
        }
        const fileInput = form.querySelector('#video') || form.querySelector('input[type="file"]');
        if (!fileInput || !fileInput.files || fileInput.files.length === 0) {
            alert('Please choose a video file.');
            return;
        }
        const formData = new FormData();
        if (currentVideoId) {
            formData.append('video_id', currentVideoId);
        }
        formData.append('video', fileInput.files[0]);
        fetch('upload_existing_video.php', { method: 'POST', body: formData })
            .then(r => r.json())
            .then(data => {
                if (data && data.success) {
                    alert('Video uploaded successfully.');
                } else {
                    alert('Upload failed: ' + (data && data.error ? data.error : 'Unknown error'));
                }
            })
            .catch(err => {
                console.error('Upload error:', err);
                alert('An error occurred during upload: ' + err.message);
            });
    });
    */

    function handleUpload(e) {
        e.preventDefault();
        const form = e.target;
        // Allow upload even if no currentVideoId; server will create a new video record
        
        const fileInput = form.querySelector('input[name="video"]');
        if (!fileInput || fileInput.files.length === 0) {
            alert('Please choose a video file.');
            return;
        }
    
        const uploadProgress = form.querySelector('.uploadProgress');
        const progressBar = uploadProgress.querySelector('.progress');
        const uploadMessage = form.querySelector('.uploadMessage');
    
        uploadProgress.style.display = 'block';
        progressBar.style.width = '0%';
        uploadMessage.textContent = 'Uploading...';
    
        const formData = new FormData();
        if (currentVideoId) {
            formData.append('video_id', currentVideoId);
        }
        formData.append('video', fileInput.files[0]);
    
        const xhr = new XMLHttpRequest();
        xhr.open('POST', 'upload_existing_video.php', true);
    
        xhr.upload.onprogress = function(e) {
            if (e.lengthComputable) {
                const percentComplete = (e.loaded / e.total) * 100;
                progressBar.style.width = percentComplete + '%';
                uploadMessage.textContent = 'Uploading... ' + Math.round(percentComplete) + '%';
            }
        };
    
        xhr.onload = function() {
            if (xhr.status === 200) {
                let data;
                try {
                    data = JSON.parse(xhr.responseText);
                } catch(e) {
                    console.error('Invalid JSON response:', xhr.responseText);
                    alert('An error occurred during upload: Invalid server response.');
                    uploadProgress.style.display = 'none';
                    return;
                }
    
                console.log('Upload response:', data);
                if (data && data.success) {
                    uploadMessage.textContent = 'Upload successful!';
                    setTimeout(() => {
                        uploadProgress.style.display = 'none';
                    }, 2000);
                    alert('Video uploaded successfully!');
                    
                    const uploadModal = document.getElementById('uploadModal');
                    if (uploadModal) {
                        uploadModal.style.display = 'none';
                    }
                    
                    // If server created a new video record, update our state
                    if (data.video_id && !currentVideoId) {
                        currentVideoId = data.video_id;
                        try {
                            localStorage.setItem('lastVideoId', String(data.video_id));
                            if (data.video_name) {
                                localStorage.setItem('lastVideoName', String(data.video_name));
                            }
                        } catch (_) {}
                    }

                    const chosenFileName = (fileInput && fileInput.files && fileInput.files[0] && fileInput.files[0].name) ? fileInput.files[0].name : (document.getElementById('videoCaptureNameDisplay')?.textContent || '').trim();
                    if (currentVideoId) {
                        switchToVideoPlayer(currentVideoId, chosenFileName);
                        // Explicitly set the player source to the new upload to guarantee playback
                        try {
                            if (window.player) {
                                const videoUrl = `get_video_file.php?video_id=${currentVideoId}&t=${Date.now()}`;
                                window.player.source = {
                                    type: 'video',
                                    sources: [{ src: videoUrl, type: 'video/mp4' }]
                                };
                            }
                        } catch (e) {
                            console.warn('Failed to set player source after upload:', e);
                        }
                        loadVideoAndDetails(currentVideoId, chosenFileName, false);
                    } else {
                        window.location.reload();
                    }
                } else {
                    uploadMessage.textContent = 'Upload failed: ' + (data.error || 'Unknown error');
                    alert('Upload failed: ' + (data.error || 'Unknown error'));
                }
            } else {
                uploadMessage.textContent = 'Upload failed with status: ' + xhr.status;
                alert('An error occurred during upload.');
            }
        };
    
        xhr.onerror = function() {
            uploadMessage.textContent = 'An error occurred during upload.';
            alert('An error occurred during upload.');
            uploadProgress.style.display = 'none';
        };
    
        xhr.send(formData);
    }
    
    document.querySelectorAll('.uploadForm').forEach(form => {
        form.addEventListener('submit', handleUpload);
    });

    function getFileNameFromUrl(urlStr) {
        try {
            const u = new URL(urlStr, window.location.href);
            const last = (u.pathname || '').split('/').pop() || '';
            return decodeURIComponent(last) || 'OneDrive Video';
        } catch (_) {
            return 'OneDrive Video';
        }
    }

    // OneDrive Progress Bar Functions
    function showOneDriveProgress(message, percentage) {
        const progressContainer = document.getElementById('oneDriveProgress');
        const progressBar = document.getElementById('oneDriveProgressBar');
        const progressText = document.getElementById('oneDriveProgressText');
        
        if (progressContainer && progressBar && progressText) {
            progressContainer.style.display = 'block';
            progressBar.style.width = percentage + '%';
            progressText.textContent = message + ' (' + percentage + '%)';
        }
    }

    function hideOneDriveProgress() {
        const progressContainer = document.getElementById('oneDriveProgress');
        if (progressContainer) {
            progressContainer.style.display = 'none';
        }
    }

    function resetOneDriveButton() {
        const oneDriveImportBtn = document.getElementById('oneDriveImportBtn');
        if (oneDriveImportBtn) {
            oneDriveImportBtn.disabled = false;
            oneDriveImportBtn.textContent = 'Import Video';
        }
    }

    // Ensure and update a small bar above Possible Improvements to copy the temp path
    function updateTempPathCopyBar() {
        try {
            const existing = document.getElementById('tempPathCopyContainer');
            const improvementsHeading = document.getElementById('improvementsHeading');
            const improvementsContainer = document.querySelector('.improvements-table-container');
            let container = existing;
            if (!container) {
                container = document.createElement('div');
                container.id = 'tempPathCopyContainer';
                container.style.cssText = 'display:inline-flex;align-items:center;gap:6px;padding:4px 8px;border:1px solid #e2e8f0;border-radius:9999px;background:#f8fafc;color:#334155;font-size:11px;'; // Removed float and margin
                // Prefer placing inside the new heading container for parallel alignment
                const headingContainer = document.querySelector('.page-heading-container');
                if (headingContainer) {
                    headingContainer.appendChild(container);
                } else {
                    // Fallbacks: next to Upload heading, then near improvements heading/container, then body
                    const uploadHeading = document.getElementById('pageUploadHeading') || document.querySelector('.main-content-wrapper > h2');
                    if (uploadHeading && uploadHeading.parentNode) {
                        uploadHeading.parentNode.insertBefore(container, uploadHeading.nextSibling);
                    } else if (improvementsHeading && improvementsHeading.parentNode) {
                        improvementsHeading.parentNode.insertBefore(container, improvementsHeading.nextSibling);
                    } else if (improvementsContainer && improvementsContainer.parentNode) {
                        improvementsContainer.parentNode.insertBefore(container, improvementsContainer);
                    } else {
                        // Fallback to top of body
                        document.body.insertBefore(container, document.body.firstChild);
                    }
                }
                // Build inner elements
                const label = document.createElement('div');
                label.id = 'tempPathLabel';
                label.style.cssText = 'flex:1;min-width:0;max-width:420px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;';
                const btn = document.createElement('button');
                btn.id = 'copyTempPathBtn';
                btn.textContent = 'Copy';
                btn.style.cssText = 'background:#0ea5e9;color:#fff;border:none;padding:4px 8px;border-radius:9999px;font-size:11px;cursor:pointer;';
                btn.addEventListener('click', async () => {
                    if (!currentTempVideoPath) {
                        alert('Temp path not available yet. Please import a OneDrive video first.');
                        return;
                    }
                    try {
                        if (navigator.clipboard && navigator.clipboard.writeText) {
                            await navigator.clipboard.writeText(currentTempVideoPath);
                        } else {
                            const ta = document.createElement('textarea');
                            ta.value = currentTempVideoPath;
                            ta.style.position = 'fixed';
                            ta.style.left = '-9999px';
                            document.body.appendChild(ta);
                            ta.focus(); ta.select();
                            try { document.execCommand('copy'); } finally { document.body.removeChild(ta); }
                        }
                        btn.textContent = 'Copied!';
                        setTimeout(() => { btn.textContent = 'Copy Temp Path'; }, 1500);
                    } catch (e) {
                        alert('Could not copy. Path: ' + currentTempVideoPath);
                    }
                });
                const linkBtn = document.createElement('button');
                linkBtn.id = 'copyOneDriveLinkBtn';
                linkBtn.textContent = 'Copy Link';
                linkBtn.style.cssText = 'background:#22c55e;color:#fff;border:none;padding:4px 8px;border-radius:9999px;font-size:11px;cursor:pointer;';
                linkBtn.addEventListener('click', async () => {
                    if (!currentOneDriveUrl) {
                        alert('No OneDrive link available yet. Paste a link and start import.');
                        return;
                    }
                    try {
                        if (navigator.clipboard && navigator.clipboard.writeText) {
                            await navigator.clipboard.writeText(currentOneDriveUrl);
                        } else {
                            const ta = document.createElement('textarea');
                            ta.value = currentOneDriveUrl;
                            ta.style.position = 'fixed';
                            ta.style.left = '-9999px';
                            document.body.appendChild(ta);
                            ta.focus(); ta.select();
                            try { document.execCommand('copy'); } finally { document.body.removeChild(ta); }
                        }
                        linkBtn.textContent = 'Copied!';
                        setTimeout(() => { linkBtn.textContent = 'Copy Link'; }, 1500);
                        // Persist the link so it remains after logout
                        try {
                            const vid = currentVideoId || initialVideoId || null;
                            const vname = getFileNameFromUrl(currentOneDriveUrl);
                            saveOneDriveLink(vid, currentOneDriveUrl, '', vname, null);
                            if (vid) { localStorage.setItem(`lastOneDriveLink:${vid}`, currentOneDriveUrl); }
                        } catch (persistErr) {
                            console.warn('Could not save OneDrive link:', persistErr);
                        }
                    } catch (e) {
                        alert('Could not copy link.');
                    }
                });
                container.appendChild(label);
                container.appendChild(btn);
                container.appendChild(linkBtn);
            }
            // Update state
            function shortenMiddle(str, maxLen = 60) {
                if (!str) return '—';
                const s = String(str);
                if (s.length <= maxLen) return s;
                const head = Math.ceil(maxLen * 0.6);
                const tail = maxLen - head - 1;
                return s.slice(0, head) + '…' + s.slice(s.length - tail);
            }
            const labelEl = document.getElementById('tempPathLabel');
            const btnEl = document.getElementById('copyTempPathBtn');
            const linkBtnEl = document.getElementById('copyOneDriveLinkBtn');
            if (labelEl) {
                labelEl.textContent = 'Temp: ' + shortenMiddle(currentTempVideoPath);
                labelEl.title = currentTempVideoPath || 'Temp path not available yet';
            }
            if (btnEl) {
                btnEl.disabled = !currentTempVideoPath;
                btnEl.style.opacity = currentTempVideoPath ? '1' : '0.6';
                btnEl.style.cursor = currentTempVideoPath ? 'pointer' : 'not-allowed';
            }
            if (linkBtnEl) {
                linkBtnEl.disabled = !currentOneDriveUrl;
                linkBtnEl.style.opacity = currentOneDriveUrl ? '1' : '0.6';
                linkBtnEl.style.cursor = currentOneDriveUrl ? 'pointer' : 'not-allowed';
            }
        } catch (e) {
            console.warn('updateTempPathCopyBar error:', e);
        }
    }

    // Persist saved local path returned by backend
    async function persistSavedPath(videoId, savedPath, savedSize) {
        try {
            if (!videoId || !savedPath) return;
            const resp = await fetch('update_video_path.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ video_id: videoId, saved_path: savedPath, saved_size: savedSize || null })
            });
            const data = await resp.json().catch(()=>({success:false}));
            if (!data.success) {
                console.warn('persistSavedPath failed:', data.error);
            }
        } catch (e) {
            console.warn('persistSavedPath error:', e);
        }
    }

    // Save OneDrive Link Function
    function saveOneDriveLink(videoId, oneDriveUrl, embedCode, videoName, tempPath = null) {
        fetch('manage_onedrive_links.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                action: 'save',
                video_id: videoId,
                onedrive_url: oneDriveUrl,
                embed_code: embedCode,
                video_name: videoName,
                temp_path: tempPath
            })
        })
        .then(async response => {
            const text = await response.text();
            try {
                return JSON.parse(text);
            } catch (e) {
                console.error('Non-JSON response from manage_onedrive_links.php (save):', text);
                throw new Error('Invalid JSON from server');
            }
        })
        .then(data => {
            if (data.success) {
                console.log('OneDrive link saved successfully');
                loadSavedOneDriveLinks(); // Refresh the saved links list
            } else {
                console.error('Failed to save OneDrive link:', data.error);
            }
        })
        .catch(error => {
            console.error('Error saving OneDrive link:', error);
        });
    }

    // Load Saved OneDrive Links Function
    function loadSavedOneDriveLinks() {
        fetch('manage_onedrive_links.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action: 'get_all' })
        })
        .then(async response => {
            const text = await response.text();
            try {
                return JSON.parse(text);
            } catch (e) {
                console.error('Non-JSON response from manage_onedrive_links.php (get_all):', text);
                throw new Error('Invalid JSON from server');
            }
        })
        .then(data => {
            const savedLinksList = document.getElementById('savedLinksList');
            if (!savedLinksList) return;
            
            if (data.success && data.links && data.links.length > 0) {
                let html = '';
                // If we don't already have a current link, set it to the one matching this video
                const vid = resolveCurrentVideoId();
                if (!currentOneDriveUrl && vid) {
                    const match = data.links.find(l => String(l.video_id || '') === String(vid));
                    if (match && match.onedrive_url) {
                        currentOneDriveUrl = match.onedrive_url;
                        try { localStorage.setItem(`lastOneDriveLink:${vid}`, currentOneDriveUrl); } catch(_) {}
                        updateTempPathCopyBar();
                    }
                }
                data.links.forEach(link => {
                    const shortUrl = link.onedrive_url.length > 50 ? 
                        link.onedrive_url.substring(0, 50) + '...' : 
                        link.onedrive_url;
                    const videoName = link.video_name || 'Unnamed Video';
                    const createdDate = new Date(link.created_at).toLocaleDateString();
                    
                    html += `
                        <div style="padding: 8px; border-bottom: 1px solid #eee; display: flex; justify-content: space-between; align-items: center;">
                            <div style="flex: 1; min-width: 0;">
                                <div style="font-weight: 500; font-size: 0.85em; color: #333; margin-bottom: 2px;">${videoName}</div>
                                <div style="font-size: 0.75em; color: #666; margin-bottom: 2px;">${createdDate}</div>
                                <div style="font-size: 0.75em; color: #888; word-break: break-all;">${shortUrl}</div>
                            </div>
                            <div style="margin-left: 8px; display: flex; gap: 4px;">
                                <button onclick="copyOneDriveLink('${link.onedrive_url.replace(/'/g, "\\'")}', '${link.embed_code ? link.embed_code.replace(/'/g, "\\'") : ''}')" 
                                        style="background: #007bff; color: white; border: none; padding: 4px 8px; border-radius: 3px; cursor: pointer; font-size: 0.75em;">Copy</button>
                                <button onclick="deleteOneDriveLink(${link.id})" 
                                        style="background: #dc3545; color: white; border: none; padding: 4px 8px; border-radius: 3px; cursor: pointer; font-size: 0.75em;">Delete</button>
                            </div>
                        </div>
                    `;
                });
                savedLinksList.innerHTML = html;
            } else {
                savedLinksList.innerHTML = '<div style="padding: 10px; text-align: center; color: #666; font-size: 0.85em;">No saved OneDrive links found</div>';
            }
        })
        .catch(error => {
            console.error('Error loading saved links:', error);
            const savedLinksList = document.getElementById('savedLinksList');
            if (savedLinksList) {
                savedLinksList.innerHTML = '<div style="padding: 10px; text-align: center; color: #dc3545; font-size: 0.85em;">Error loading saved links</div>';
            }
        });
    }

    // Copy OneDrive Link Function
    window.copyOneDriveLink = function(url, embedCode) {
        const textToCopy = embedCode || url;
        
        const onSuccess = () => {
            alert('OneDrive link copied to clipboard!');
            // Auto-paste into the textarea
            const oneDriveUrlTa = document.getElementById('oneDriveUrl');
            if (oneDriveUrlTa) {
                oneDriveUrlTa.value = textToCopy;
            }
            // Persist the URL (not embed) so it remains after logout until a new link is added
            try {
                currentOneDriveUrl = url || textToCopy;
                const vid = resolveCurrentVideoId();
                if (currentOneDriveUrl && vid) {
                    localStorage.setItem(`lastOneDriveLink:${vid}`, currentOneDriveUrl);
                }
                updateTempPathCopyBar();
            } catch (_) {}
        };

        // Try using the modern clipboard API
        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(textToCopy)
                .then(onSuccess)
                .catch(err => {
                    console.error('Failed to copy: ', err);
                    fallbackCopyTextToClipboard(textToCopy, onSuccess);
                });
        } else {
            fallbackCopyTextToClipboard(textToCopy, onSuccess);
        }
    };

    // Fallback copy function for older browsers
    function fallbackCopyTextToClipboard(text, onSuccessCb) {
        const textArea = document.createElement("textarea");
        textArea.value = text;
        textArea.style.position = "fixed";
        textArea.style.left = "-999999px";
        textArea.style.top = "-999999px";
        document.body.appendChild(textArea);
        textArea.focus();
        textArea.select();
        
        try {
            const successful = document.execCommand('copy');
            if (successful) {
                if (typeof onSuccessCb === 'function') { onSuccessCb(); }
                else {
                    alert('OneDrive link copied to clipboard!');
                    const oneDriveUrlTa = document.getElementById('oneDriveUrl');
                    if (oneDriveUrlTa) { oneDriveUrlTa.value = text; }
                }
            } else {
                alert('Failed to copy link. Please copy manually:\n\n' + text);
            }
        } catch (err) {
            console.error('Fallback: Oops, unable to copy', err);
            alert('Failed to copy link. Please copy manually:\n\n' + text);
        }
        
        document.body.removeChild(textArea);
    }

    // Delete OneDrive Link Function
    window.deleteOneDriveLink = function(linkId) {
        if (confirm('Are you sure you want to delete this saved OneDrive link?')) {
            fetch('manage_onedrive_links.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    action: 'delete',
                    link_id: linkId
                })
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    alert('OneDrive link deleted successfully');
                    loadSavedOneDriveLinks(); // Refresh the list
                } else {
                    alert('Failed to delete OneDrive link: ' + data.error);
                }
            })
            .catch(error => {
                console.error('Error deleting OneDrive link:', error);
                alert('Error deleting OneDrive link');
            });
        }
    };

    });