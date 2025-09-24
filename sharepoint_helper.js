(function() {
    // This script is injected into the page to handle the SharePoint video embed
    const videoContainer = document.querySelector('.upload-interface-wrapper');
    if (!videoContainer) return;

    // Create a button to trigger OneDrive embed mode
    const createEmbedModeBtn = () => {
        const btn = document.createElement('button');
        btn.textContent = 'Use SharePoint Embed';
        btn.style.cssText = 'position:fixed; bottom:20px; right:20px; z-index:10000; background:#007bff; color:white; padding:10px; border:none; border-radius:5px;';
        btn.onclick = () => {
            const url = prompt('Enter SharePoint/OneDrive video URL or embed code:');
            if (!url) return;
            
            // Get the current video ID
            let videoId;
            
            // First try from URL query parameter
            const urlParams = new URLSearchParams(window.location.search);
            videoId = urlParams.get('video_id');
            
            // If no videoId in URL, try from the page's dataset
            if (!videoId) {
                const bodyEl = document.querySelector('body');
                if (bodyEl && bodyEl.dataset.videoId) {
                    videoId = bodyEl.dataset.videoId;
                }
            }
            
            // If still no videoId, check if currentVideoId is defined in the global scope
            if (!videoId && typeof currentVideoId !== 'undefined') {
                videoId = currentVideoId;
            }
            
            if (!videoId) {
                // Create a new video record if there's no current video
                createNewVideoAndEmbed(url);
                return;
            }
            
            // Proceed with existing video ID
            embedSharePointVideo(videoId, url);
        };
        document.body.appendChild(btn);
    };
    
    // Function to create a new video and embed SharePoint content
    function createNewVideoAndEmbed(url) {
        const videoName = prompt('Enter a name for this video:');
        if (!videoName) return;
        
        fetch('create_video.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                name: videoName
            })
        })
        .then(response => {
            if (!response.ok) {
                throw new Error(`HTTP error! Status: ${response.status}`);
            }
            return response.text().then(text => {
                try {
                    return JSON.parse(text);
                } catch (e) {
                    console.error('Invalid JSON response:', text);
                    throw new Error('Server returned invalid JSON');
                }
            });
        })
        .then(data => {
            if (data.success && data.video_id) {
                // Now embed with the new video ID
                embedSharePointVideo(data.video_id, url);
            } else {
                throw new Error(data.error || 'Failed to create new video');
            }
        })
        .catch(err => {
            alert('Error creating video: ' + err.message);
        });
    }
    
    // Function to embed SharePoint video with a given ID
    function embedSharePointVideo(videoId, url) {
        // Show loading indicator
        const loadingDiv = document.createElement('div');
        loadingDiv.textContent = 'Importing video...';
        loadingDiv.style.cssText = 'position:fixed; top:50%; left:50%; transform:translate(-50%, -50%); background:rgba(0,0,0,0.7); color:white; padding:20px; border-radius:5px; z-index:10001;';
        document.body.appendChild(loadingDiv);
        
        // Send to backend
        fetch('import_sharepoint_video.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                video_id: videoId,
                sharepoint_url: url,
                embed_code: url.includes('<iframe') ? url : ''
            })
        })
        .then(response => {
            if (!response.ok) {
                throw new Error(`HTTP error! Status: ${response.status}`);
            }
            return response.text().then(text => {
                try {
                    return JSON.parse(text);
                } catch (e) {
                    console.error('Invalid JSON response:', text);
                    throw new Error('Server returned invalid JSON');
                }
            });
        })
        .then(data => {
            // Remove loading indicator
            document.body.removeChild(loadingDiv);
            
            if (data.success) {
                // Create embed iframe
                let iframeHtml;
                if (data.embed_code && data.embed_code.includes('<iframe')) {
                    // Use embed code
                    const modifiedCode = data.embed_code
                        .replace(/width="[^"]*"/, 'width="100%"')
                        .replace(/height="[^"]*"/, 'height="100%"');
                    iframeHtml = modifiedCode;
                } else {
                    // Create basic iframe
                    iframeHtml = `<iframe src="${data.sharepoint_url}" width="100%" height="100%" frameborder="0" allowfullscreen></iframe>`;
                }
                
                // Update page
                const pageHeading = document.getElementById('pageUploadHeading');
                if (pageHeading) pageHeading.textContent = data.video_name;
                
                // Replace upload form with iframe
                videoContainer.style.cssText = 'flex:1; display:flex; padding:0; border:0; background-color:#000; border-radius:8px; position:relative;';
                videoContainer.innerHTML = `
                    <div style="width:100%; height:100%; overflow:hidden;">
                        ${iframeHtml}
                    </div>
                    <button id="deleteVideoBtn" style="position:absolute; top:10px; right:10px; background:#dc3545; color:white; border:none; padding:8px; border-radius:50%; cursor:pointer; width:32px; height:32px; display:flex; align-items:center; justify-content:center;">
                        <span class="material-symbols-outlined" style="font-size:18px;">close</span>
                    </button>
                `;
                
                // Add delete handler
                document.getElementById('deleteVideoBtn').onclick = () => {
                    if (confirm('Remove this video?')) {
                        location.reload();
                    }
                };
                
                alert('SharePoint video embedded successfully!');
            } else {
                alert('Error: ' + (data.error || 'Unknown error'));
            }
        })
        .catch(err => {
            // Remove loading indicator
            if (document.body.contains(loadingDiv)) {
                document.body.removeChild(loadingDiv);
            }
            console.error('SharePoint import error:', err);
            alert('Error importing video: ' + err.message);
        });
    }
    
    // Add the button when the page loads
    createEmbedModeBtn();
})();