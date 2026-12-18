import{useEffect as h,useRef as x}from"react";import{useEffect as w}from"react";var l=(...a)=>{let o=new Set;return a.forEach(r=>{r&&r.split(/\s+/).filter(Boolean).forEach(c=>{o.add(c)})}),Array.from(o).join(" ")};import{jsx as u,jsxs as C}from"react/jsx-runtime";var g=(a,o)=>`${a}-${o}-tab`,v=(a,o)=>`${a}-${o}-panel`,k=(a,o)=>({role:"tabpanel",id:v(a,o),"aria-labelledby":g(a,o),tabIndex:0});function _({tabs:a,activeKey:o,onChange:r,ariaLabel:c,idPrefix:i="mc-tab",fill:p=!1,className:b}){let s=t=>{let n=a.filter(y=>!y.disabled);if(n.length===0)return;let e=Math.max(0,n.findIndex(y=>y.key===o)),d=e;switch(t.key){case"ArrowRight":case"ArrowDown":d=(e+1)%n.length;break;case"ArrowLeft":case"ArrowUp":d=(e-1+n.length)%n.length;break;case"Home":d=0;break;case"End":d=n.length-1;break;default:return}t.preventDefault();let f=n[d].key;r(f),document.getElementById(g(i,f))?.focus()};return u("ul",{className:l("nav nav-tabs mc-tabs",p&&"nav-fill",b),role:"tablist","aria-label":c,onKeyDown:s,children:a.map(t=>{let n=t.key===o;return u("li",{className:"nav-item",role:"presentation",children:C("button",{id:g(i,t.key),className:l("nav-link mc-tabs__link",n&&"active"),type:"button",role:"tab","aria-selected":n,"aria-controls":v(i,t.key),tabIndex:n?0:-1,disabled:t.disabled,onClick:()=>r(t.key),children:[t.icon&&u("i",{className:`bi ${t.icon} mc-tabs__icon`,"aria-hidden":"true"}),u("span",{className:"mc-tabs__label",children:t.label}),t.badge!==void 0&&t.badge!==null&&t.badge!==""&&u("span",{className:"mc-tabs__badge",children:t.badge})]})},t.key)})})}import{Fragment as T,jsx as m,jsxs as N}from"react/jsx-runtime";function B({value:a,onChange:o,mode:r="visual",onModeChange:c,labels:i,idPrefix:p="mc-email-body-editor"}){let b=x(null);h(()=>{let e=b.current;!e||document.activeElement===e||e.innerHTML!==a&&(e.innerHTML=a||"")},[a,r]);let s=(e,d)=>{b.current?.focus(),document.execCommand(e,!1,d),o(b.current?.innerHTML||"")},t=()=>{let e=window.prompt(i.linkurl||"Link URL")?.trim();e&&(!c&&!/^(https?:\/\/|mailto:|tel:|\/(?![\\/])|#)/i.test(e)||s("createLink",e))},n=[{key:"bold",icon:"bi-type-bold",label:i.formatbold||"Bold",onClick:()=>s("bold")},{key:"italic",icon:"bi-type-italic",label:i.formatitalic||"Italic",onClick:()=>s("italic")},{key:"bullet",icon:"bi-list-ul",label:i.formatbulletlist||"Bulleted list",onClick:()=>s("insertUnorderedList")},{key:"numbered",icon:"bi-list-ol",label:i.formatnumberedlist||"Numbered list",onClick:()=>s("insertOrderedList")},{key:"link",icon:"bi-link-45deg",label:i.formatlink||"Link",onClick:t},{key:"unlink",icon:"bi-link",label:i.formatunlink||"Remove link",onClick:()=>s("unlink")},{key:"clear",icon:"bi-eraser",label:i.formatclear||"Clear formatting",onClick:()=>s("removeFormat")}];return N("div",{className:l("mc-email-body-editor"),children:[c&&m(_,{activeKey:r,ariaLabel:i.bodyeditormode||"Body editor mode",className:"mc-email-body-editor__tabs",idPrefix:p,onChange:c,tabs:[{key:"visual",label:i.bodyvisual||"Visual editor",icon:"bi-window"},{key:"html",label:i.bodyhtml||"HTML",icon:"bi-code-slash"}]}),m("div",{className:l("mc-email-body-editor__panel"),...c?k(p,r):{},children:r==="visual"?N(T,{children:[m("div",{className:l("mc-email-body-editor__toolbar"),"aria-label":i.formattoolbar||"Formatting toolbar",children:n.map(e=>m("button",{"aria-label":e.label,className:l("mc-button mc-email-body-editor__tool"),onMouseDown:d=>d.preventDefault(),onClick:e.onClick,title:e.label,type:"button",children:m("i",{className:`bi ${e.icon}`,"aria-hidden":"true"})},e.key))}),m("div",{className:l("mc-form-control mc-email-body-editor__visual"),contentEditable:!0,onInput:e=>o(e.currentTarget.innerHTML),onPaste:c?void 0:e=>{e.preventDefault(),s("insertText",e.clipboardData.getData("text/plain"))},ref:b,role:"textbox","aria-label":i.body,"aria-multiline":"true",suppressContentEditableWarning:!0})]}):m("textarea",{className:l("form-control form-control-sm mc-code-textarea mc-email-body-editor__html"),onChange:e=>o(e.target.value),rows:14,value:a})})]})}export{B as EmailBodyEditor};
/**
 * Runtime design-system helpers for Modern Commerce React surfaces.
 *
 * @module     local_moderncommerce/design_system
 * @copyright  2025 Adebare Showemimo | adebareshowemimo@gmail.com | support@agunfoninteractivity.com | www.agunfoninteractivity.com
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
/**
 * Reusable Modern Commerce tab navigation for React screens. Emits proper
 * Bootstrap `nav nav-tabs` markup with full WAI-ARIA tab semantics (roving
 * tabindex + arrow-key navigation), reskinned to the mc-* design system.
 *
 * @module     local_moderncommerce/tabs
 * @copyright  2025 Adebare Showemimo | adebareshowemimo@gmail.com | support@agunfoninteractivity.com | www.agunfoninteractivity.com
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
/**
 * Shared Modern Commerce email body editor.
 *
 * Stores and returns HTML, while giving non-technical admins a visual editing
 * surface for common formatting tasks.
 *
 * @module     local_moderncommerce/email_body_editor
 * @copyright  2025 Adebare Showemimo | adebareshowemimo@gmail.com | support@agunfoninteractivity.com | www.agunfoninteractivity.com
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
