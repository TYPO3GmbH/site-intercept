// Everything else comes with hottie-ui: each script loads once its markup is on the page
const scripts = [
    ['#documentation_deployment_repositoryUrl', () => import('./scripts/repository-type.js')],
];

for (const [selector, load] of scripts) {
    if (document.querySelector(selector) !== null) {
        load().catch(console.error);
    }
}
