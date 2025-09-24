// ... existing JavaScript ...

                const handleSuccess = (data) => {
                    // The backend downloaded the file, now play it with Plyr
                    switchToVideoPlayer(videoId, videoName);
                    if (window.player) {
                        window.player.source = {
                            type: 'video',
                            sources: [{ src: data.temp_video_url, type: 'video/mp4' }],
                        };
                    }
                    if (oneDriveAuthPopup && !oneDriveAuthPopup.closed) {
                        try { oneDriveAuthPopup.close(); } catch (_) {}
                    }
                    alert('OneDrive video downloaded and ready to play!');
                    loadVideoAndDetails(videoId, videoName, false);
                };

                const handleAuthRequired = () => {
                    // Open a popup for user to log in to SharePoint/OneDrive
                    if (!oneDriveAuthPopup || oneDriveAuthPopup.closed) {
                        try {
                            oneDriveAuthPopup = window.open(processedData, 'onedriveLogin', 'width=900,height=700');
                        } catch (e) {
                            console.warn('Popup blocked:', e);
                        }
                        alert('A login window was opened. Please sign in to OneDrive/SharePoint, then we\'ll retry automatically.');
                    }

                    // Set up a function to get cookies from the popup
                    const getCookiesFromPopup = () => {
                        try {
                            if (oneDriveAuthPopup && !oneDriveAuthPopup.closed) {
                                return oneDriveAuthPopup.document.cookie;
                            }
                        } catch(e) {
                            console.warn('Unable to access popup cookies:', e);
                        }
                        return '';
                    };
                    
                    // Retry after a short delay
                    const retry = () => {
                        retryCount++;
                        const cookieStr = getCookiesFromPopup();
                        
                        fetch('download_video_from_onedrive.php', {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json' },
                            body: JSON.stringify({
                                video_id: videoId,
                                oneDriveUrl: processedData,
                                embed_code: embedCode,
                                cookie: cookieStr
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
                        })
                        .then(res => {
                            if (res && res.success) {
                                handleSuccess(res);
                            } else if (retryCount < maxRetries && res && res.auth_needed) {
                                setTimeout(retry, 5000);
                            } else {
                                const extra = res && res.raw ? ('\nDetails: ' + String(res.raw).slice(0,200)) : '';
                                alert('Failed to process OneDrive video after login attempts: ' + (res && res.error ? res.error : 'Unknown error') + extra);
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
                            const extra = data && data.raw ? ('\nDetails: ' + String(data.raw).slice(0,200)) : '';
                            alert('Failed to process OneDrive video: ' + (data && data.error ? data.error : 'Unknown error') + extra);
                        }
                    })
                    .catch(err => {
                        console.error('OneDrive processing error:', err);
                        alert('An error occurred while processing the OneDrive link: ' + err.message);
                    });
            });
        }
    }

