class DisplaySettingsModel {
  bool checkInEnabled;
  bool bookingEnabled;
  bool hasCustomBooking;
  int checkInGracePeriod;
  int checkInMinutes;
  bool calendarEnabled;
  bool hideAdminActions;
  String? textAvailable;
  String? textTransitioning;
  String? textReserved;
  String? textCheckin;
  bool showMeetingTitle;
  String? logoUrl;
  String? backgroundImageUrl;

  /// 'classic' (the original look) or 'glass'.
  String theme;
  String fontFamily;
  String cancelPermission;
  String borderThickness;
  bool advertisementEnabled;
  String? advertisementImageUrl;
  int advertisementInterval;
  int advertisementDuration;
  bool timelineWidgetEnabled;
  String timelineWidgetMode;
  bool extendEnabled;
  bool showOrganizer;
  bool showMeetingLocation;
  String fontSizeRoomName;
  String fontSizeClock;
  String fontSizeTitle;
  String fontSizeDetails;
  String fontSizeButtons;
  String fontSizeToolbar;
  String fontSizeCalendar;
  bool ledEnabled;

  /// The password of the panel's LED API. Only sent to the tablet assigned to the display.
  String? ledPassword;

  DisplaySettingsModel({
    required this.checkInEnabled,
    required this.bookingEnabled,
    required this.hasCustomBooking,
    required this.checkInGracePeriod,
    required this.checkInMinutes,
    required this.calendarEnabled,
    required this.hideAdminActions,
    this.textAvailable,
    this.textTransitioning,
    this.textReserved,
    this.textCheckin,
    required this.showMeetingTitle,
    this.logoUrl,
    this.backgroundImageUrl,
    this.theme = 'classic',
    required this.fontFamily,
    this.cancelPermission = 'all',
    this.borderThickness = 'medium',
    this.advertisementEnabled = false,
    this.advertisementImageUrl,
    this.advertisementInterval = 5,
    this.advertisementDuration = 15,
    this.timelineWidgetEnabled = false,
    this.timelineWidgetMode = 'none',
    this.extendEnabled = false,
    this.showOrganizer = false,
    this.showMeetingLocation = false,
    this.fontSizeRoomName = 'normal',
    this.fontSizeClock = 'normal',
    this.fontSizeTitle = 'normal',
    this.fontSizeDetails = 'normal',
    this.fontSizeButtons = 'normal',
    this.fontSizeToolbar = 'normal',
    this.fontSizeCalendar = 'normal',
    this.ledEnabled = false,
    this.ledPassword,
  });

  factory DisplaySettingsModel.fromJson(Map data) {
    return DisplaySettingsModel(
      checkInEnabled: data['check_in_enabled'] ?? false,
      bookingEnabled: data['booking_enabled'] ?? false,
      hasCustomBooking: data['has_custom_booking'] ?? false,
      checkInGracePeriod: data['check_in_grace_period'] ?? 5,
      checkInMinutes: data['check_in_minutes'] ?? 15,
      calendarEnabled: data['calendar_enabled'] ?? false,
      hideAdminActions: data['hide_admin_actions'] ?? false,
      textAvailable: data['text_available'],
      textTransitioning: data['text_transitioning'],
      textReserved: data['text_reserved'],
      textCheckin: data['text_checkin'],
      showMeetingTitle: data['show_meeting_title'] ?? true,
      logoUrl: data['logo_url'],
      backgroundImageUrl: data['background_image_url'],
      // Classic against a backend that predates themes, the look every display had until then.
      theme: data['theme'] ?? 'classic',
      fontFamily: data['font_family'] ?? 'Inter',
      cancelPermission: data['cancel_permission'] ?? 'all',
      borderThickness: data['border_thickness'] ?? 'medium',
      advertisementEnabled: data['advertisement_enabled'] ?? false,
      advertisementImageUrl: data['advertisement_image_url'],
      advertisementInterval: data['advertisement_interval'] ?? 5,
      advertisementDuration: data['advertisement_duration'] ?? 15,
      timelineWidgetEnabled: data['timeline_widget_enabled'] ?? false,
      timelineWidgetMode: data['timeline_widget_mode'] ?? 'none',
      extendEnabled: data['extend_enabled'] ?? false,
      showOrganizer: data['show_organizer'] ?? false,
      // Defaults to false, the same as the setting itself: a tablet talking to a backend
      // that predates it leaves the location line out rather than printing it forever.
      showMeetingLocation: data['show_meeting_location'] ?? false,
      fontSizeRoomName: data['font_size_room_name'] ?? 'normal',
      fontSizeClock: data['font_size_clock'] ?? 'normal',
      fontSizeTitle: data['font_size_title'] ?? 'normal',
      fontSizeDetails: data['font_size_details'] ?? 'normal',
      fontSizeButtons: data['font_size_buttons'] ?? 'normal',
      fontSizeToolbar: data['font_size_toolbar'] ?? 'normal',
      fontSizeCalendar: data['font_size_calendar'] ?? 'normal',
      // Off unless the portal says so: a tablet must never probe a port nobody asked it to.
      ledEnabled: data['led_enabled'] ?? false,
      ledPassword: data['led_password'],
    );
  }

  Map<String, dynamic>? toJson() {
    return {
      'check_in_enabled': checkInEnabled,
      'booking_enabled': bookingEnabled,
      'has_custom_booking': hasCustomBooking,
      'check_in_grace_period': checkInGracePeriod,
      'check_in_minutes': checkInMinutes,
      'calendar_enabled': calendarEnabled,
      'hide_admin_actions': hideAdminActions,
      'text_available': textAvailable,
      'text_transitioning': textTransitioning,
      'text_reserved': textReserved,
      'text_checkin': textCheckin,
      'show_meeting_title': showMeetingTitle,
      'logo_url': logoUrl,
      'background_image_url': backgroundImageUrl,
      'theme': theme,
      'font_family': fontFamily,
      'cancel_permission': cancelPermission,
      'border_thickness': borderThickness,
      'advertisement_enabled': advertisementEnabled,
      'advertisement_image_url': advertisementImageUrl,
      'advertisement_interval': advertisementInterval,
      'advertisement_duration': advertisementDuration,
      'timeline_widget_enabled': timelineWidgetEnabled,
      'timeline_widget_mode': timelineWidgetMode,
      'extend_enabled': extendEnabled,
      'show_organizer': showOrganizer,
      'show_meeting_location': showMeetingLocation,
      'font_size_room_name': fontSizeRoomName,
      'font_size_clock': fontSizeClock,
      'font_size_title': fontSizeTitle,
      'font_size_details': fontSizeDetails,
      'font_size_buttons': fontSizeButtons,
      'font_size_toolbar': fontSizeToolbar,
      'font_size_calendar': fontSizeCalendar,
      'led_enabled': ledEnabled,
    };
  }
}
