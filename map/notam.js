(() => {
  "use strict";

  window.YCNotam = {
    create(ctx) {
      const { map, api, esc, popup, setStatus, bbox, getTimeIso } = ctx;
      const SOURCE = "yc-notam";
      const MIN_ZOOM = 5;
      const color = [
        "match",["get","display_group"],
        "AERIAL_SPORT","#00c5b9",
        "RESTRICTED_AIRSPACE","#ff5f6d",
        "AERIAL_SURVEY","#ff9b4a",
        "TRAINING_MILITARY","#d9e1e5",
        "OTHER","#4f8cff",
        "#ffd35f"
      ];
      const approx = ["qline-coordinate","airport-location"];
      let active = false;
      let controller = null;
      let requestSeq = 0;
      let retryTimer = null, retryAt = 0, retries = 0;
      let pendingMapping = false, pendingProgress = '';
      let displayed = false, shownPopup = null;
      let displayedAt = null, viewLoaded = false, partial = false, lastQueryUtc = null;
      const MAX_AUTO_RETRIES = 6;
      const toggle = document.querySelector('[data-nav-layer="notam"]');
      const enabled = () => active && Boolean(toggle?.checked);
      const note = () => document.getElementById("notam-time-status");
      const statusDot = () => document.getElementById("status-dot");

      function english(){return document.documentElement.lang==="en";}
      function updateLastQuery(){
        const el=document.getElementById("notam-last-query");
        if(!el)return;
        el.hidden=!enabled()||!lastQueryUtc;
        if(lastQueryUtc){
          el.dateTime=lastQueryUtc;
          el.textContent=(english()?"Last query: ":"Son sorgu: ")+lastQueryUtc.slice(11,19)+" UTC";
          el.title=english()?"Last successful map query, not FAA synchronization time.":"Son başarılı harita sorgusu; FAA senkronizasyon saati değildir.";
        }
      }
      function updateViewHint(){
        const hint=document.getElementById("notam-view-hint");if(!hint)return;
        let message="";
        if(enabled()){
          if(map.getZoom()<MIN_ZOOM)message=english()?"Zoom in to display NOTAMs":"NOTAM'ları görmek için yakınlaştırın";
          else if(partial)message=english()?"Too many NOTAMs — zoom in":"Çok fazla NOTAM var — yakınlaştırın";
        }
        if(hint.textContent!==message)hint.textContent=message;
        hint.hidden=!message;
      }
      function selectedLabel() {
        return getTimeIso().slice(0,16).replace("T"," ") + "Z";
      }

      function setNote(text) {
        const el = note();
        if (el) el.textContent = text;
      }

      function setLoading(value) {
        statusDot()?.classList.toggle("loading", Boolean(value));
      }

      function visibility() { return enabled() ? "visible" : "none"; }
      function syncVisibility() {
        ["nav-notam-fill","nav-notam-line","nav-notam-approx-line","nav-notam-circle","nav-notam-label"].forEach(id=>{
          if(map.getLayer(id)) map.setLayoutProperty(id,"visibility",visibility());
        });
      }

      function addLayers() {
        if (map.getSource(SOURCE)) return;
        map.addSource(SOURCE,{type:"geojson",data:{type:"FeatureCollection",features:[]}});
        map.addLayer({
          id:"nav-notam-fill",type:"fill",source:SOURCE,minzoom:MIN_ZOOM,
          filter:["all",["==",["get","layer"],"notam"],["==",["geometry-type"],"Polygon"]],
          paint:{"fill-color":color,"fill-opacity":["interpolate",["linear"],["zoom"],5,.05,8,.10,11,.17]},
          layout:{visibility:visibility()}
        });
        map.addLayer({
          id:"nav-notam-line",type:"line",source:SOURCE,minzoom:MIN_ZOOM,
          filter:["all",["==",["get","layer"],"notam"],["!",["in",["get","geometry_source"],["literal",approx]]]],
          paint:{"line-color":color,"line-width":["interpolate",["linear"],["zoom"],5,1.2,8,1.8,11,2.7],"line-opacity":["interpolate",["linear"],["zoom"],5,.72,9,.96]},
          layout:{visibility:visibility()}
        });
        map.addLayer({
          id:"nav-notam-approx-line",type:"line",source:SOURCE,minzoom:MIN_ZOOM,
          filter:["all",["==",["get","layer"],"notam"],["in",["get","geometry_source"],["literal",approx]]],
          paint:{"line-color":color,"line-width":["interpolate",["linear"],["zoom"],5,1,8,1.5,11,2.2],"line-opacity":.76,"line-dasharray":[2,1.8]},
          layout:{visibility:visibility()}
        });
        map.addLayer({
          id:"nav-notam-circle",type:"circle",source:SOURCE,minzoom:MIN_ZOOM,
          filter:["all",["==",["get","layer"],"notam"],["==",["geometry-type"],"Point"]],
          paint:{"circle-radius":["interpolate",["linear"],["zoom"],5,4,8,5.5,11,7.5],"circle-color":color,"circle-opacity":.96,"circle-stroke-color":"#06111a","circle-stroke-width":1.4},
          layout:{visibility:visibility()}
        });
        map.addLayer({
          id:"nav-notam-label",type:"symbol",source:SOURCE,filter:["==",["get","layer"],"notam"],minzoom:8,
          layout:{visibility:visibility(),"text-field":["step",["zoom"],["coalesce",["get","semantic_class"],["get","category"],"NOTAM"],10,["coalesce",["get","ident"],"NOTAM"]],"text-size":["interpolate",["linear"],["zoom"],8,8.5,10,10,13,11.5],"text-font":["Noto Sans Regular"],"text-offset":[.75,.75],"text-optional":true},
          paint:{"text-color":color,"text-halo-color":"#06111a","text-halo-width":1.6}
        });

        const ids = ["nav-notam-fill","nav-notam-line","nav-notam-approx-line","nav-notam-circle","nav-notam-label"];
        const tolerance = matchMedia("(pointer: coarse)").matches ? 18 : 10;
        function pick(point) {
          if(!enabled() || !displayed || !viewLoaded || map.getZoom()<MIN_ZOOM) return null;
          const area=[[point.x-tolerance,point.y-tolerance],[point.x+tolerance,point.y+tolerance]];
          return map.queryRenderedFeatures(area,{layers:ids.filter(id=>map.getLayer(id))})[0] || null;
        }
        map.on("mousemove",e=>{if(enabled())map.getCanvas().style.cursor=pick(e.point)?"pointer":"";});
        map.on("click",e=>{const feature=pick(e.point);if(feature)showCard(feature,e.lngLat);});
      }

      function infoRow(label,value){
        if(value===null||value===undefined||value==="")return "";
        return `<div><span>${esc(label)}</span><strong>${esc(value)}</strong></div>`;
      }

      async function showCard(feature,lngLat){
        const p=feature.properties||{};
        let rows="";
        rows+=infoRow("Location",p.icao_location||p.location);
        rows+=infoRow("Class",p.classification);
        rows+=infoRow("Selected UTC",selectedLabel());
        rows+=infoRow("Valid from",p.effective_start);
        rows+=infoRow("Valid to",p.effective_end_raw||p.effective_end);
        rows+=infoRow("Schedule",p.schedule);
        rows+=infoRow("Schedule state",p.schedule_state ? String(p.schedule_state).toUpperCase() : null);
        rows+=infoRow("Lower",p.lower_limit);
        rows+=infoRow("Upper",p.upper_limit);
        rows+=infoRow("Type",p.semantic_class||p.category);
        rows+=infoRow("Map source",p.geometry_accuracy||p.geometry_source);
        const html=`<div class="popup-grid">${rows}</div><div class="notam-text" data-notam-detail>Loading NOTAM text…</div>`;
        shownPopup?.remove();
        const viewSeq=requestSeq;
        const pop=popup(lngLat,p.ident||"NOTAM","FAA.GOV NOTAM SERVICE",html,{maxWidth:"420px",raw:true});
        shownPopup=pop;
        if(!p.nms_id)return;
        try{
          const q=new URLSearchParams({action:"detail",id:String(p.nms_id),at:getTimeIso()});
          const r=await fetch(`${api.notam}?${q}`,{cache:"no-store"});
          const d=await r.json().catch(()=>null);
          if(viewSeq!==requestSeq||!enabled()||!displayed||!viewLoaded||shownPopup!==pop)return;
          if(isIndexPending(r,d)){
            const seq=cancelLoad();
            waitForIndex(r,seq,d);
            return;
          }
          const target=pop?.getElement()?.querySelector("[data-notam-detail]");
          if(!target)return;
          if(!r.ok||!d?.ok||!d?.notam){target.textContent="NOTAM text could not be loaded.";return;}
          target.textContent=d.notam.text||"NOTAM text is unavailable.";
        }catch{
          if(viewSeq!==requestSeq||shownPopup!==pop)return;
          const target=pop?.getElement()?.querySelector("[data-notam-detail]");
          if(target)target.textContent="NOTAM text could not be loaded.";
        }
      }

      function renderCoverage(payload) {
        const unresolved = Number(payload?.referenceResolution?.unresolved) || 0;
        const sync=payload?.dataStatus;
        const freshness=sync&&sync.ready!==true
          ? " Dataset not confirmed current ("+String(sync.status||"unknown")+")."+(sync.lastSuccessfulSyncUtc?" Last successful FAA update: "+sync.lastSuccessfulSyncUtc+" UTC.":"")
          : "";
        const limitNote=payload?.truncated?" Result limit reached; zoom in to see all matching geometries.":"";
        const unmappedNote=Number(payload?.mapping?.unmapped||0)>0?" Only prepared geometries are displayed; unmapped and text-only NOTAMs remain in the NOTAM list.":"";
        const note = (message) => setNote(message + freshness + limitNote + unmappedNote + (unresolved > 0
          ? " "+unresolved+" unresolved cancellation/replacement references across the dataset; related NOTAMs may still appear." : ""));
        const selected = payload?.atUtc
          ? String(payload.atUtc).slice(0,16).replace("T"," ") + "Z"
          : selectedLabel();
        const coverage = payload?.coverage || {};
        if (coverage.mode === "future") {
          note(`Future view · ${selected} · currently published NOTAMs only.`);
          return;
        }
        if (coverage.mode === "historical") {
          if (coverage.complete === false) {
            const from = coverage.completeFromUtc
              ? String(coverage.completeFromUtc).slice(0,16).replace("T"," ") + "Z"
              : null;
            note(from
              ? `Historical view · ${selected} · coverage may be incomplete before ${from}.`
              : `Historical view · ${selected} · coverage may be incomplete.`);
          } else {
            note(`Historical view · ${selected} · validity, cancellation, replacement and schedule evaluated for this UTC.`);
          }
          return;
        }
        note(`${selected} · valid and schedule-active NOTAM geometries.`);
      }

      function cancelLoad(){
        ++requestSeq;
        if(retryTimer!==null){clearTimeout(retryTimer);retryTimer=null;}
        controller?.abort();controller=null;
        return requestSeq;
      }
      function invalidateView(){
        viewLoaded=false;
        shownPopup?.remove();shownPopup=null;
        map.getCanvas().style.cursor="";
      }
      function clearDisplayed(){
        if(displayed)map.getSource(SOURCE)?.setData({type:"FeatureCollection",features:[]});
        displayed=false;displayedAt=null;partial=false;
        invalidateView();updateViewHint();
      }
      function isIndexPending(response,payload){
        return response.status===503&&(payload?.referenceIndex==="pending"||payload?.mapping==="pending");
      }
      function retryDelay(response){
        const value=String(response.headers?.get("Retry-After")||"").trim();
        let delay=30000;
        if(/^\d+$/.test(value))delay=Math.max(30000,Number(value)*1000);
        else if(value){const date=Date.parse(value);if(Number.isFinite(date))delay=Math.max(30000,date-Date.now());}
        return Math.max(delay,Math.min(60000,30000+15000*retries));
      }
      function queueRetry(seq){
        if(seq!==requestSeq||!enabled()||map.getZoom()<MIN_ZOOM)return;
        const delay=Math.max(0,retryAt-Date.now());
        if(retries>=MAX_AUTO_RETRIES||!Number.isFinite(delay)||delay>300000){
          setLoading(false);
          setStatus(displayed?"NOTAM NOT CURRENT":"NOTAM UNAVAILABLE",true);
          setNote(displayed?"":(pendingMapping?"Mapping preparation":"Reference index preparation")+" is still in progress. Automatic retry paused. Check Health and select NOTAM again when ready.");
          return;
        }
        setStatus(displayed?"NOTAM NOT CURRENT":pendingMapping?"MAPPING UPDATING":"NOTAM UPDATING",displayed);
        setLoading(true);
        setNote(displayed?"":(pendingMapping?"NOTAM mapping is being prepared."+pendingProgress:"NOTAM reference index is being updated.")+" Retrying in "+Math.ceil(delay/1000)+"s.");
        retryTimer=setTimeout(()=>{
          retryTimer=null;
          if(seq!==requestSeq||!enabled()||map.getZoom()<MIN_ZOOM)return;
          retries++;
          void load(true);
        },delay);
      }
      function waitForIndex(response,seq,payload){
        pendingMapping=payload?.mapping==='pending';
        pendingProgress=pendingMapping&&Number(payload.total)>0?' '+Number(payload.processed||0).toLocaleString('en-US')+' / '+Number(payload.total).toLocaleString('en-US')+' processed.':'';
        invalidateView();
        retryAt=Date.now()+retryDelay(response);
        queueRetry(seq);
      }

      async function load(automatic=false){
        const seq=cancelLoad();
        updateLastQuery();updateViewHint();
        if(!enabled()){
          clearDisplayed();
          setLoading(false);
          return;
        }
        if(map.getZoom()<MIN_ZOOM){
          clearDisplayed();
          setLoading(false);
          setStatus("NOTAM");
          setNote("");
          return;
        }
        const requestedAt=getTimeIso();
        // Keep the last successful view while refreshing the same selected UTC.
        // Never show geometries from a different selected UTC, or allow stale popups.
        if(displayedAt!==requestedAt)clearDisplayed();
        else invalidateView();
        if(!automatic&&retries>=MAX_AUTO_RETRIES&&Date.now()>=retryAt)retries=0;
        // A viewport/time change cannot bypass the server's retry window.
        if(Date.now()<retryAt){
          await Promise.resolve();
          queueRetry(seq);
          return;
        }
        const requestController=new AbortController();controller=requestController;
        const selected=selectedLabel();
        setStatus("NOTAM UPDATING");
        setLoading(true);
        setNote(displayed?"":"Updating NOTAM view for "+selected+"…");
        const b=bbox(.38);
        const q=new URLSearchParams({action:"map",z:String(Math.floor(map.getZoom())),at:requestedAt,...b});
        try{
          const r=await fetch(api.notam+"?"+q,{cache:"no-store",signal:requestController.signal});
          const d=await r.json().catch(()=>null);
          if(seq!==requestSeq||!enabled()||map.getZoom()<MIN_ZOOM)return;
          if(isIndexPending(r,d)){
            waitForIndex(r,seq,d);
            return;
          }
          if(!r.ok||!d?.ok||d?.data?.type!=="FeatureCollection"||!Array.isArray(d.data.features))throw new Error(d?.referenceIndex==="invalid"?"Reference index could not be verified. Check Health.":d?.mapping==="error"?"Mapping engine could not complete. Check Health.":d?.error||"HTTP "+r.status);
          retryAt=0;retries=0;pendingMapping=false;pendingProgress='';
          map.getSource(SOURCE)?.setData(d.data);
          displayed=true;displayedAt=requestedAt;viewLoaded=true;partial=Boolean(d.truncated);
          lastQueryUtc=new Date().toISOString();updateLastQuery();updateViewHint();
          setLoading(false);
          const skipped=Number(d.schedule?.outside||d.schedule?.outsideSchedule||0);
          const unknown=Number(d.schedule?.unknown||0);
          const stale=d.dataStatus&&d.dataStatus.ready!==true;
          setStatus(stale?"NOTAM NOT CURRENT":d.truncated?"NOTAM PARTIAL":"NOTAM",Boolean(stale||d.truncated));
          renderCoverage(d);
          if(skipped>0||unknown>0){
            const base=note()?.textContent||"";
            const extra=[skipped>0?skipped+" outside schedule":null,unknown>0?unknown+" schedule unparsed":null].filter(Boolean).join(" · ");
            if(extra)setNote(base+" "+extra+".");
          }
        }catch(e){
          if(e?.name==="AbortError"||seq!==requestSeq||!enabled())return;
          retryAt=0;retries=0;
          invalidateView();
          setLoading(false);
          setStatus(displayed?"NOTAM NOT CURRENT":"NOTAM ERROR",true);
          setNote(displayed?"":"NOTAM view could not be updated for "+selected+". "+(e?.message||"Request failed."));
        }finally{
          if(controller===requestController)controller=null;
        }
      }

      toggle?.addEventListener("change",()=>{syncVisibility();load();});
      return {
        init(){
          addLayers();
          map.on("zoom",updateViewHint);
          window.addEventListener("yc:languagechange",()=>{updateLastQuery();updateViewHint();});
          updateLastQuery();updateViewHint();
        },
        setActive(value){
          active=Boolean(value);
          if(active&&toggle)toggle.checked=true;
          syncVisibility();
          if(active)load();
          else{
            cancelLoad();
            clearDisplayed();
            setLoading(false);updateLastQuery();updateViewHint();
          }
        },
        refresh(){load();},
        searchLocal(){return[];}
      };
    }
  };
})();
