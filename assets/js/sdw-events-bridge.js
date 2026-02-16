console.log("وضعیت لاگین:", wpUser.auth.isLoggedIn);

if (wpUser.auth.isLoggedIn) {
    console.log("نام کاربر:", wpUser.auth.user.username);
    console.log("شماره تلفن:", wpUser.auth.user.phone);
}

window.addEventListener('sadar_wizard_event', function(e) {
    const eventData = e.detail;

    if (!window.sdw_api_config) return;

    fetch(sdw_api_config.root + 'sdw/v1/events', {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            'X-WP-Nonce': sdw_api_config.nonce
        },
        body: JSON.stringify(eventData)
    })
        .then(response => response.json())
        .then(data => {
            console.log('API Response:', data);
        })
        .catch(error => {
            console.error('API Error:', error);
        });
});