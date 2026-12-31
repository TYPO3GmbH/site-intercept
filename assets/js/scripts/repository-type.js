const types = {
    'https://github.com': 'github',
    'https://gitlab.com': 'gitlab',
    'https://bitbucket.org': 'bitbucket-cloud',
};

const url = document.getElementById('documentation_deployment_repositoryUrl');
const select = document.getElementById('documentation_deployment_repositoryType');

// The host of a known service decides the type
url.addEventListener('change', () => {
    const host = Object.keys(types).find((address) => url.value.startsWith(address));
    const type = types[host];

    select.toggleAttribute('readonly', type !== undefined);
    for (const option of select.options) {
        option.disabled = type !== undefined && option.value !== type;
    }
    if (type !== undefined) {
        select.value = type;
    }
});
