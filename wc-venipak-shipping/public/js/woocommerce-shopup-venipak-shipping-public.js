(function( $ ) {
  'use strict';

  window.venipakShipping = {
    markers: new Map(),
    init,
  };

  function escHtml(str) {
    if (!str) return '';
    var div = document.createElement('div');
    div.appendChild(document.createTextNode(str));
    return div.innerHTML;
  }

  // The remote area of the point the server was last told about (by an order review refresh or a submit), '' when
  // none. The server prices the order by that point, and each area has its own surcharge, so only a pick in another
  // area (or in none) can change the price.
  let lastSentPointArea = '';

  // The selected point is kept in localStorage ('lspp'), so the select comes back with it after an order review
  // refresh, which renders it anew, with or without the map.
  function rememberSelection(value) {
    localStorage.setItem('lspp', value);
  }

  // The remote_area the server put on each point of the list: the id of the point's area, '' when none.
  function remoteAreaOfPoint(value) {
    const points = window.venipakShipping.pickupPoints || [];
    const point = points.find((candidate) => String(candidate.id) === String(value));
    return point ? point.remote_area : '';
  }

  // The classic checkout sends the selected point with every submit, and with every order review refresh once one
  // is selected (while the list loads the select is empty and the server keeps the point it has).
  $(document).ajaxSend(function (event, jqXHR, settings) {
    const selectNode = $('select[name="venipak_pickup_point"]');
    if (!selectNode.length) return;
    const value = selectNode.val() || '';
    const isSubmit = settings.url.includes('wc-ajax=checkout');
    const isRefresh = settings.url.includes('wc-ajax=update_order_review');
    const sendsPoint = isSubmit || (isRefresh && value !== '');
    if (!sendsPoint) return;

    const data = settings.data ? settings.data.split('&') : [];
    data.push('venipak_pickup_point=' + encodeURIComponent(value));
    settings.data = data.join('&');
    if (value) {
      lastSentPointArea = remoteAreaOfPoint(value);
      // A submit refused for a changed price refreshes the order review: the select must come back with this point.
      rememberSelection(value);
    }
  });

  // Every selection (the list, or a map marker) is remembered. The totals are refreshed only when the pick can change
  // the price: the chosen pickup method has a remote area surcharge (the template marks the select) and the point is
  // in another area than the one sent last (or in none). Each refresh redraws the picker and its map, so it is not
  // done for nothing.
  // Restoring the selection after a refresh triggers change again, but then nothing is new.
  $(document).on('change', 'select.venipak_pickup_point', function () {
    const value = $(this).val() || '';
    if (!value) return;
    rememberSelection(value);
    if ($(this).attr('data-remote-area-fee') === '1' && remoteAreaOfPoint(value) !== lastSentPointArea) {
      $(document.body).trigger('update_checkout');
    }
  });

  // A refused order can mean the cart changed and a listed point no longer takes it: the next redraw of the picker
  // asks for the list again instead of using the one kept for this country.
  $(document).on('checkout_error', function () {
    window.venipakShipping.selectedCountry = null;
  });

  $(document).ready(function() {
    // Function to handle the appearance of the select element
    function initializeSelect() {
      if ($('#venipak_pickup_point').length) {
        window.venipakShipping.init();
      } else {
        observeDOM('#venipak_pickup_point', initializeSelect);
      }
    }
  
    // Setup a mutation observer to watch for DOM changes
    function observeDOM(selector, callback) {
      const observer = new MutationObserver((mutations) => {
        mutations.forEach((mutation) => {
          if (mutation.type === 'childList') {
            let elementFound = Array.from(mutation.addedNodes).some(node =>
              node.matches && node.matches(selector) ||
              (node.querySelector && node.querySelector(selector))
            );
            if (elementFound) {
              callback();
              observer.disconnect();  // Stop observing after initialization
            }
          }
        });
      });
  
      // Start observing the body for changes
      observer.observe(document.body, { childList: true, subtree: true });
    }
  
    // Function to handle selection logic
    function handleSelection() {
      const selectedShippingMethod = $('input[name="shipping_method[0]"]:checked').val() || $('input[name="shipping_method[0]"]').val();
      if (selectedShippingMethod && selectedShippingMethod.includes('shopup_venipak_shipping_pickup_method')) {
        initializeSelect();
      }
    }
  
    // Check and handle the shipping method on load and on change
    $(document).on('change', 'input[name="shipping_method[0]"]', handleSelection);
    observeDOM('input[name="shipping_method[0]"]', handleSelection);  // Start observing for the shipping method input
  });


  async function init() {
    if (window.venipakShipping.isInitializing) return;
    window.venipakShipping.isInitializing = true;
    try {
    // Show loading state
    showPickupListLoading();
    
    await fetchCheckoutSettings();
    let pickupPointsCollection = await fetchPickupPoints();
    const isPickupFilter = $('#is_pickup_filter').length ? $('#is_pickup_filter').is(":checked") : true;
    const isLockerFilter = $('#is_locker_filter').length ? $('#is_locker_filter').is(":checked") : true;
    if (!isPickupFilter) {
      pickupPointsCollection = pickupPointsCollection.filter(row => row.type === 3);
    }
    if (!isLockerFilter) {
      pickupPointsCollection = pickupPointsCollection.filter(row => row.type === 1);
    }
    if (!window.initGoogleMap && window.venipakShipping.settings.is_map_enabled) {
      await initMap(pickupPointsCollection);
    } else if (window.venipakShipping.settings.is_map_enabled) {
      window.initGoogleMap();
    }
    initPickupSelect(pickupPointsCollection);
    hidePickupListLoading();
    if (window.venipakShipping.settings.is_map_enabled) {
      drawPickupMarkers(pickupPointsCollection);
      initHomeDisplayButton();
      $('#venipak-map').show();
      const lspp = localStorage.getItem('lspp');
      const map = window.venipakShipping.map;
      if (map && lspp && window.venipakShipping.markers.has(+lspp)) {
        // The order review refresh renders the info box anew, empty.
        setSelectedPickupInfo(pickupPointsCollection.find(row => row.id === +lspp));
        window.venipakShipping.activeMarker = window.venipakShipping.markers.get(+lspp);
        map.setCenter(window.venipakShipping.activeMarker.getPosition());
        map.setZoom(15);
        map.setMapTypeId(google.maps.MapTypeId.TERRAIN);
        map.setMapTypeId(google.maps.MapTypeId.ROADMAP);
      } else {
        showAllMarkers();
      }
    }
    if ($('.points-filter').length) {
      $('.points-filter').change(() => {
        $('.points-filter').off('change');
        showPickupListLoading();
        init();
      });
    }
    } finally {
      window.venipakShipping.isInitializing = false;
    }
  }

  function showAllMarkers() {
    window.venipakShipping.map.setCenter(window.venipakShipping.mapBounds.getCenter());
    window.venipakShipping.map.fitBounds(window.venipakShipping.mapBounds);
  }

  function drawHomeMarker() {
    draw();
    async function draw() {
      const map = window.venipakShipping.map;
      if (!map) return;
      const address = $('#billing_address_1').val();
      const city = $('#billing_city').val();
      const postcode = $('#billing_postcode').val();
      let position = await getUserLocation(address, city, postcode);
      if (!position || !position.lat || !position.lng) {
        position = await getLocationByIp();
      }
      if (window.venipakShipping.homeMarker) {
        window.venipakShipping.homeMarker.setMap(null);
      }
      window.venipakShipping.homeMarker = new google.maps.Marker({
        position,
        map,
      });
      map.setCenter(position);
      map.setZoom(15);
      map.setMapTypeId(google.maps.MapTypeId.TERRAIN);
      map.setMapTypeId(google.maps.MapTypeId.ROADMAP);
    }
  }

  function drawPickupMarkers(pickupPointsCollection) {
    const map = window.venipakShipping.map;
    const pickup_image = window.venipakShipping.settings.pickup_marker;
    const locker_image = window.venipakShipping.settings.locker_marker;
    const markers = [];
    // Clear old markers before drawing new ones
    window.venipakShipping.markers.forEach(function(marker) {
      marker.setMap(null);
    });
    window.venipakShipping.markers.clear();
    if (window.venipakShipping.markerClusterer) {
      window.venipakShipping.markerClusterer.clearMarkers();
    }
    window.venipakShipping.mapBounds = new google.maps.LatLngBounds();
    for (let i = 0; i < pickupPointsCollection.length; i++) {
      const marker = pickupPointsCollection[i];
      const markerEntity = new google.maps.Marker({
        position: { lat: parseFloat(marker.lat), lng: parseFloat(marker.lng) },
        map,
        title: marker.display_name,
        icon: marker.type === 1 ? pickup_image : locker_image,
      });
      window.venipakShipping.markers.set(marker.id, markerEntity);
      markers.push(markerEntity);
      markerEntity.addListener('click', () => {
        $('.venipak_pickup_point').val(marker.id).trigger('change');
        window.venipakShipping.activeMarker = markerEntity;
        setSelectedPickupInfo(marker);
      });
      const infoWindow = getInfoWindow(marker);
      markerEntity.addListener('mouseover', function() {
        infoWindow.open(map, this);
      });

      // assuming you also want to hide the infowindow when user mouses-out
      markerEntity.addListener('mouseout', function() {
        infoWindow.close();
      });
      window.venipakShipping.mapBounds.extend(markerEntity.getPosition());
    }
    window.venipakShipping.markerClusterer = new markerClusterer.MarkerClusterer({ map, markers });
  }

  function getInfoWindow(marker) {
    const { display_name, address, city, zip, working_hours } = marker;
    let contentString = `<span>${escHtml(display_name)}<br /><small>${escHtml(address)}, ${escHtml(city)}, ${escHtml(zip)}</small></span>`;
    if (working_hours) {
      contentString += getWorkingHours(working_hours);
    }

    return new google.maps.InfoWindow({
      content: contentString,
    });
  }

  function getWorkingHours(data) {
    let result = '';
    const hoursCollection = JSON.parse(data);
    let dayFrom = 0;
    let dayTo = 0;
    let i = 0;
    while (dayTo < hoursCollection.length - 1) {
      if (i === 0) {
        dayFrom = i;
        dayTo = i;
        i++;
        continue
      }
      if (i < hoursCollection.length - 1 && JSON.stringify(hoursCollection[i]) === JSON.stringify(hoursCollection[dayFrom])) {
        dayTo = i;
        i++;
        continue;
      } else {
        if (i === hoursCollection.length - 1) {
          dayTo++;
        }
        result += `<div>${getDaysString(dayFrom, dayTo)}: ${hoursCollection[dayFrom].from_h.padStart(2, "0")}:${hoursCollection[dayFrom].from_m.padStart(2, "0")} - ${hoursCollection[dayTo].to_h.padStart(2, "0")}:${hoursCollection[dayTo].to_m.padStart(2, "0")}</div>`;
        dayFrom = dayTo + 1;
        dayTo = dayFrom;
        i++;
      }
    }
    return result;
  }

  function getDaysString(dayFrom, dayTo) {
    if (dayFrom === dayTo) {
      return getName(dayFrom);
    }
    return `${getName(dayFrom)}-${getName(dayTo)}`;

    function getName(day) {
      switch (day) {
        case 0: return 'I';
        case 1: return 'II';
        case 2: return 'III';
        case 3: return 'IV';
        case 4: return 'V';
        case 5: return 'VI';
        case 6: return 'VII';
      }
    }
  }

  async function getUserLocation(address, city, postcode) {
    if (!address) {
      return await getLocationByIp();
    }
    return new Promise((resolve) => {
      $.get(
        `https://maps.googleapis.com/maps/api/geocode/json?address=${address}+${city}+${postcode}&key=${window.venipakShipping.settings.googlemap_api_key}`,
        function(data) {
          if (!data.results || data.results.length === 0) {
            return resolve(null);
          }
          if (data.results[0] && data.results[0].geometry) {
            return resolve(data.results[0].geometry.location);
          }
          return resolve(null);
        },'json')
      .fail(function() {
        resolve(null);
      });
    });
  }

  function getLocationByIp() {
    return new Promise((resolve) => {
      if (!navigator.geolocation) {
        return resolve(null);
      }
      navigator.geolocation.getCurrentPosition(
        function(position) {
          return resolve({ lat: position.coords.latitude, lng: position.coords.longitude });
        },
        function() {
          return resolve(null);
        },
        { timeout: 10000 }
      );
    });
  }

  function initMap() {
    if (window.initGoogleMap) {
      return new Promise((resolve) => {
        resolve(window.venipakShipping.map);
      })
    }
    return new Promise((resolve, reject) => {
      const script = document.createElement('script');
      script.src = `https://maps.googleapis.com/maps/api/js?key=${window.venipakShipping.settings.googlemap_api_key}&callback=initGoogleMap&loading=async`;
      script.defer = true;
      document.head.appendChild(script);
      window.initGoogleMap = function() {
        if (typeof google === 'undefined') return;
        window.venipakShipping.map = new google.maps.Map(document.getElementById("venipak-map"));
        return resolve(window.venipakShipping.map);
      }
    });
  }

  function setSelectedPickupInfo(data) {
    const { id, display_name, address, city, working_hours } = data;
    let result = `<div><div><b>${escHtml(display_name)}</b></div><div>${escHtml(address)}, ${escHtml(city)}</div></div>`;
    if (working_hours) {
      result += getWorkingHours(working_hours);
    }
    $('#selected-pickup-info').html(result);
    rememberSelection(id);
  }

  async function findAddressByInputText() {
    const map = window.venipakShipping.map;
    if (!map) return;
    const text = $('.select2-search__field').val();
    const position = await getCustomLocation(text);
    if (position && position.lat && position.lng) {
      map.setCenter(position);
      map.setZoom(15);
    }
  }

  function getCustomLocation(keyword) {
    return new Promise((resolve) => {
      $.get(
        `https://maps.googleapis.com/maps/api/geocode/json?address=${keyword}&key=${window.venipakShipping.settings.googlemap_api_key}`,
        (data) => {
          if (!data.results || data.results.length === 0) {
            return resolve(null);
          }
          if (data.results[0] && data.results[0].geometry && data.results[0].geometry.location) {
            return resolve(data.results[0].geometry.location);
          }
          return resolve(null);
        },
        'json',
      ).fail(function() {
        resolve(null);
      });
    });
  }

  function showPickupListLoading() {
    if ($('.venipak_pickup_point').length) {
      if ($('.venipak_pickup_point').hasClass('select2-hidden-accessible')) {
        // Select2 is initialized, update it
        $('.venipak_pickup_point').html('<option value=""></option>').prop('disabled', true);
        $('.venipak_pickup_point').trigger('change.select2');
        $('.venipak_pickup_point').addClass('venipak-loading');
        // Also add class to Select2 container
        $('.venipak_pickup_point').next('.select2-container').find('.select2-selection--single').addClass('venipak-loading');
      } else {
        // Select2 not initialized yet
        $('.venipak_pickup_point').html('<option value=""></option>').prop('disabled', true);
        $('.venipak_pickup_point').addClass('venipak-loading');
      }
    }
  }

  function hidePickupListLoading() {
    $('.venipak_pickup_point').prop('disabled', false).removeClass('venipak-loading');
    // Remove from Select2 container as well
    $('.venipak_pickup_point').next('.select2-container').find('.select2-selection--single').removeClass('venipak-loading');
  }

  function initPickupSelect(collection) {
    const map = window.venipakShipping.map;
    const $select = $('.venipak_pickup_point');
    // Placeholder shown while no pickup point is selected. The empty <option>
    // can be blanked during loading, so we rely on Select2's placeholder option
    // (translated string comes from the template's data-placeholder attribute).
    const placeholderText = $select.data('placeholder') || $select.find('option[value=""]').text() || '';
    $select.select2({
      data: collection.map(value => ({
        id: value.id,
        text: `${value.display_name}|${value.address}|${value.city}|${value.zip}`,
      })),
      // matcher: matchCustom,
      templateResult,
      templateSelection,
      placeholder: placeholderText,
      width: '100%',
    });
    const lspp = localStorage.getItem('lspp');
    if (lspp) {
      $('.venipak_pickup_point').val(lspp).trigger('change');
    }
    if (map) {
      $('.venipak_pickup_point').off('select2:select');
      $('.venipak_pickup_point').on('select2:select', function (e) {
        const markerData = collection.find(row => row.id === +e.params.data.id);
        if (markerData && window.venipakShipping.markers.has(markerData.id)) {
          window.venipakShipping.activeMarker = window.venipakShipping.markers.get(markerData.id);
          map.setCenter(window.venipakShipping.activeMarker.getPosition());
          map.setZoom(15);
          map.setMapTypeId(google.maps.MapTypeId.TERRAIN);
          map.setMapTypeId(google.maps.MapTypeId.ROADMAP);
          setSelectedPickupInfo(markerData);
        }
      });

    }

    function templateResult (item) {
      if (!item.id) return item.text;
      const [text, address, city, zip] = item.text.split('|');
      return $(`<span>${escHtml(text)}<br /><small>${escHtml(address)}, ${escHtml(city)}, ${escHtml(zip)}</small></span>`);
    }
    function templateSelection (item) {
      if (!item.id) return item.text;
      const [text] = item.text.split('|');
      return text;
    }

    function matchCustom(params, data) {
      // If there are no search terms, return all of the data
      if ($.trim(params.term) === '') {
        return data;
      }

      // Do not display the item if there is no 'text' property
      if (typeof data.text === 'undefined') {
        return null;
      }

      if (data.text.toLowerCase().includes(params.term.toLowerCase())) {
        return data;
      }

      // Return `null` if the term should not be displayed
      return null;
    }
  }

  function fetchPickupPoints() {
    return new Promise((resolve, reject) => {
      if (window.venipakShipping.pickupPoints && shippingCountry() === window.venipakShipping.selectedCountry) return resolve(window.venipakShipping.pickupPoints);

      // Show loading if select exists
      if ($('.venipak_pickup_point').length && $('.venipak_pickup_point').hasClass('select2-hidden-accessible')) {
        showPickupListLoading();
      }
      
      $.get(window.adminUrl + 'admin-ajax.php', { 'action': 'woocommerce_venipak_shipping_pickup_points' }, function(data) {
        window.venipakShipping.pickupPoints = data;
        window.venipakShipping.selectedCountry = shippingCountry();
        return resolve(window.venipakShipping.pickupPoints);
      }, 'json').fail(function() {
        hidePickupListLoading();
      });
    });
  }

  // The server lists the points of the shipping country: the billing country unless "Ship to a different address?" is ticked.
  function shippingCountry() {
    return $('#ship-to-different-address-checkbox').is(':checked') ? $('#shipping_country').val() : $('#billing_country').val();
  }

  function fetchCheckoutSettings() {
    return new Promise((resolve, reject) => {
      if (window.venipakShipping.settings) return resolve(window.venipakShipping.settings);

      $.get(window.adminUrl + 'admin-ajax.php', { 'action': 'woocommerce_venipak_shipping_checkout_settings' }, function(data) {
        window.venipakShipping.settings = data;
        return resolve(window.venipakShipping.settings);
      }, 'json').fail(function() {
        resolve(null);
      });
    });
  }

  function debounce(func, wait, immediate) {
    var timeout;
    return function() {
      var context = this, args = arguments;
      var later = function() {
        timeout = null;
        if (!immediate) func.apply(context, args);
      };
      var callNow = immediate && !timeout;
      clearTimeout(timeout);
      timeout = setTimeout(later, wait);
      if (callNow) func.apply(context, args);
    };
  };

  function initHomeDisplayButton() {
    const map = window.venipakShipping.map;
    $( '#billing_address_1' ).change(function() {
      const address = $('#billing_address_1').val();
      if (address !== '' && window.venipakShipping.settings.is_map_enabled) {
        $('#show-venipak-map').show();
      } else {
        $('#show-venipak-map').hide();
      }
    });
    $('#show-venipak-map').on('click', function() {
      drawHomeMarker(map);
    });
    $( "#billing_address_1" ).trigger( "change" );
  }
})( jQuery );
